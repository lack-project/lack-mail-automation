<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

use Lack\MailAutomation\Attributes\OnFolderAutomation;
use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Contact\CardDavContactStore;
use Lack\MailAutomation\Runtime\DeliveryJournal;
use Lack\MailAutomation\Runtime\MailActionExecutor;
use Lack\MailAutomation\Runtime\Rule;
use Phore\Log\PhoreLogger;
use Phore\MailClient\Email;
use Phore\MailClient\Internal\Reference;
use Phore\MailClient\MailboxConfig;
use Phore\MailClient\MailboxFolder;
use Phore\MailClient\MailClient;
use Phore\ObjectStore\ObjectStore;

final class MailAutomation
{
    public const DEFAULT_AUTOMATION_FLAGS = [
        'processed' => 'lack_processed',
        'error' => 'lack_error',
        'actionRequired' => 'lack_action_required',
    ];

    private PhoreLogger $logger;
    private DeliveryJournal $deliveries;
    private MailActionExecutor $executor;
    /** @var array{processed:string,error:string,actionRequired:string} */
    private array $automationFlags;
    /** @var list<Rule> */
    private array $rules = [];
    /** @var array<string,true> */
    private array $ruleIds = [];
    /** @var array<string,true> Messages handed off for the next run. */
    private array $deferred = [];
    private int $order = 0;
    private string $inboxFolder;
    private string $sentFolder;
    /** @var resource|null */
    private $runLock = null;

    /**
     * Wire an explicit runtime, primarily for programmatic integrations.
     *
     * Normal applications use fromConfig(). The same mailbox's workers must
     * share one ObjectStore and process lock. Contacts are optional only for
     * low-level rules that do not access the address book.
     *
     * @param ObjectStore $objectStore Private storage for pending delivery markers.
     * @param list<string> $historyFolders Additional archives for live correspondence.
     * @throws \InvalidArgumentException When the mailbox has no From address.
     * @example $automation = new MailAutomation($client, $objects, $cardDav, lockFile: '/run/mail.lock');
     * @see self::fromConfig()
     */
    public function __construct(
        private MailClient $client,
        ObjectStore $objectStore,
        private ?CardDavContactStore $contactStore = null,
        ?DraftSender $sender = null,
        ?PhoreLogger $logger = null,
        Folder|string $inboxFolder = Folder::Inbox,
        Folder|string $sentFolder = Folder::Sent,
        private ?string $lockFile = null,
        private array $historyFolders = [],
    ) {
        if ($client->fromAddress() === null) {
            throw new \InvalidArgumentException('Mail automation requires a configured From address.');
        }
        $this->logger = ($logger ?? PhoreLogger::GetInstance())->scope('mailAutomation');
        $this->inboxFolder = $this->resolveFolder($inboxFolder);
        $this->sentFolder = $this->resolveFolder($sentFolder);
        $this->automationFlags = array_replace(self::DEFAULT_AUTOMATION_FLAGS, $client->automationFlags());
        $this->deliveries = new DeliveryJournal($objectStore, $client->accountId());
        $this->executor = new MailActionExecutor($client, $sender);
    }

    /**
     * Connect the configured mailbox and discover its semantic actions.
     *
     * Uses the address book's existing ObjectStore for the small delivery
     * journal. No SQLite path, history database or provider session is created.
     *
     * @example return MailAutomation::fromConfig(new MailAutomationConfig($mailbox, $actions, $cardDav));
     * @see MailAutomationConfig
     */
    public static function fromConfig(MailAutomationConfig $config): self
    {
        $mailbox = is_string($config->mailbox) ? MailboxConfig::fromFile($config->mailbox) : $config->mailbox;
        $automation = new self(
            client: $mailbox->connect(),
            objectStore: $config->cardDav->objectStore(),
            contactStore: $config->cardDav,
            logger: $config->logger,
            lockFile: $config->lockFile,
            historyFolders: $config->historyFolders,
        );
        $automation->scanAutomations(
            $config->actionsDirectory,
            $config->actionPattern,
            aiOptions: $config->aiOptions,
            flagUnhandled: $config->flagUnhandled,
        );
        return $automation;
    }

    public function logger(): PhoreLogger
    {
        return $this->logger;
    }

    public function onFolder(Folder|string $folder): FolderRegistration
    {
        return new FolderRegistration($this, $folder);
    }

    public function register(
        Folder|string $folder,
        callable $matches,
        callable $handle,
        int $priority = 0,
        ?string $automationId = null,
        bool $active = true,
        ?string $flag = null,
    ): void {
        $id = $automationId ?? $this->inferId($handle);
        if (isset($this->ruleIds[$id])) { throw new \InvalidArgumentException('Duplicate automationId: ' . $id); }
        $this->ruleIds[$id] = true;
        $this->rules[] = new Rule(
            $folder,
            \Closure::fromCallable($matches),
            \Closure::fromCallable($handle),
            $priority,
            $id,
            $active,
            $flag,
            $this->order++,
        );
        $this->logger->debug('Registered automation {} for folder {}', [$id, $folder instanceof Folder ? $folder->value : $folder]);
    }

    /**
     * Register semantic handlers directly, including their declared source folders.
     * All objects in this call share one AI choice set. Standard folders are
     * resolved once and deduplicated; no application-owned forwarding adapter is needed.
     *
     * @param object|list<object> $rules Objects with public #[OnMailAction] methods.
     * @param array<string,mixed> $aiOptions Options passed to phore/ai-harness.
     * @param bool $flagUnhandled Mark uncertain/unmatched mail for manual review.
     * @param int $priority Priority relative to legacy folder rules.
     * @param string $automationId Unique registration group ID.
     * @throws \InvalidArgumentException For invalid or duplicate registrations.
     * @example $automation->addMailActions([new LeadActions(), new ProfileActions()]);
     * @see Attributes\OnMailAction
     */
    public function addMailActions(
        object|array $rules,
        array $aiOptions = [],
        bool $flagUnhandled = false,
        int $priority = 0,
        string $automationId = 'ai-mail-actions',
    ): self {
        if (trim($automationId) === '') {
            throw new \InvalidArgumentException('Mail action automationId must not be empty.');
        }
        $matcher = new Analysis\MailActionMatcher(
            $rules, $aiOptions, $flagUnhandled,
        );
        $folders = [];
        foreach ($matcher->folders() as $folder) {
            $resolved = $this->resolveFolder($folder);
            $folders[$resolved] = $automationId . ':' . hash('sha256', $resolved);
        }
        // Validate the complete group before adding any folder to the engine.
        foreach ($folders as $id) {
            if (isset($this->ruleIds[$id])) {
                throw new \InvalidArgumentException('Duplicate automationId: ' . $id);
            }
        }
        foreach ($folders as $folder => $id) {
            $this->register((string)$folder, static fn(Email $mail, MailContext $context): bool => true, $matcher, $priority, $id);
        }
        return $this;
    }

    /**
     * Register one AI-routed mail action.
     */
    public function addMailAutomation(
        object $action,
        array $aiOptions = [],
        bool $flagUnhandled = false,
    ): self {
        return $this->addMailActions(
            [$action],
            $aiOptions,
            $flagUnhandled,
            automationId: 'ai-mail-action:' . hash('sha256', $action::class),
        );
    }

    /**
     * Recursively load attributed action classes from a directory.
     *
     * Files are selected by filename pattern. Every concrete class declared in
     * those files with an OnMailAction attribute is instantiated without
     * constructor arguments and registered as one shared AI choice set.
     */
    public function scanAutomations(
        string $directory,
        string $pattern = '*Action.php',
        array $aiOptions = [],
        bool $flagUnhandled = false,
    ): self {
        if (!is_dir($directory)) {
            throw new \InvalidArgumentException('Automation directory does not exist: ' . $directory);
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(
                $directory,
                \FilesystemIterator::SKIP_DOTS,
            ),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || !fnmatch($pattern, $file->getFilename())) {
                continue;
            }
            $path = $file->getRealPath();
            if ($path === false) {
                continue;
            }
            $files[$path] = true;
            require_once $path;
        }

        $actions = [];
        foreach (get_declared_classes() as $class) {
            $reflection = new \ReflectionClass($class);
            $file = $reflection->getFileName();
            $real = $file === false ? false : realpath($file);
            if ($real === false || !isset($files[$real]) || $reflection->isAbstract()) {
                continue;
            }

            $hasAction = $reflection->getAttributes(OnMailAction::class) !== [];
            if (!$hasAction) {
                foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                    if ($method->getAttributes(OnMailAction::class) !== []) {
                        $hasAction = true;
                        break;
                    }
                }
            }
            if (!$hasAction) {
                continue;
            }

            $constructor = $reflection->getConstructor();
            if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
                throw new \InvalidArgumentException(
                    'Scanned mail action requires constructor arguments: ' . $class,
                );
            }
            $actions[] = $reflection->newInstance();
        }

        if ($actions === []) {
            throw new \InvalidArgumentException(
                'No OnMailAction classes found in ' . $directory . ' matching ' . $pattern,
            );
        }

        return $this->addMailActions(
            $actions,
            $aiOptions,
            $flagUnhandled,
            automationId: 'ai-mail-scan:' . hash('sha256', realpath($directory) . "\0" . $pattern),
        );
    }

    public function addRules(object|callable|string $rules): self
    {
        if (is_string($rules) && function_exists($rules)) {
            $this->registerAttributedCallable(new \ReflectionFunction($rules), $rules);
            return $this;
        }
        if (is_object($rules)) {
            $reflection = new \ReflectionObject($rules);
            if (is_callable($rules) && $reflection->hasMethod('__invoke')) {
                $method = $reflection->getMethod('__invoke');
                $attributes = [...$reflection->getAttributes(OnFolderAutomation::class), ...$method->getAttributes(OnFolderAutomation::class)];
                $this->registerFromAttributes($attributes, $rules, $reflection->getShortName());
            }
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getName() === '__invoke') { continue; }
                $attributes = $method->getAttributes(OnFolderAutomation::class);
                if ($attributes !== []) {
                    $this->registerFromAttributes($attributes, [$rules,$method->getName()], $reflection->getShortName() . '::' . $method->getName());
                }
            }
            return $this;
        }
        if (is_callable($rules)) {
            $reflection = new \ReflectionFunction(\Closure::fromCallable($rules));
            $this->registerAttributedCallable($reflection, $rules);
            return $this;
        }
        throw new \InvalidArgumentException('Unsupported rule registration.');
    }

    private function registerAttributedCallable(\ReflectionFunction $reflection, callable $callable): void
    {
        $this->registerFromAttributes($reflection->getAttributes(OnFolderAutomation::class), $callable, $reflection->getName());
    }

    private function registerFromAttributes(array $attributes, callable $callable, string $defaultId): void
    {
        if ($attributes === []) { throw new \InvalidArgumentException('No OnFolderAutomation attribute found.'); }
        foreach ($attributes as $index => $attribute) {
            /** @var OnFolderAutomation $config */
            $config = $attribute->newInstance();
            $matches = $config->flag === null
                ? static fn(Email $mail, MailContext $context): bool => true
                : static fn(Email $mail, MailContext $context): bool => $context->hasFlag($config->flag);
            $this->register(
                $config->folder,
                $matches,
                $callable,
                $config->priority,
                $config->automationId ?? ($index === 0 ? $defaultId : $defaultId . '#' . ($index + 1)),
                $config->active,
                $config->flag,
            );
        }
    }

    private function inferId(callable $callable): string
    {
        if (is_array($callable)) {
            $class = is_object($callable[0]) ? $callable[0]::class : (string)$callable[0];
            return basename(str_replace('\\','/',$class)) . '::' . $callable[1];
        }
        if (is_string($callable)) { return $callable; }
        if (is_object($callable) && !$callable instanceof \Closure) { return basename(str_replace('\\','/',$callable::class)); }
        return 'closure-' . ($this->order + 1);
    }

    /**
     * Process unblocked messages in registered folders, Sent before Inbox.
     *
     * Each run starts a fresh IMAP scan. Only processing flags survive; page
     * cursors are local variables. Dry-run invokes handlers and saves only
     * recipient-free preview drafts, discarding contact and object changes.
     *
     * @param bool $dryRun Preview without business-state changes.
     * @param bool $singleRun Stop after the next unblocked message, including no match.
     * @return RunReport Processing counts and errors.
     * @example $report = $automation->run(dryRun: true, singleRun: true);
     * @see self::runMail()
     */
    public function run(bool $dryRun = false, bool $singleRun = false): RunReport
    {
        $this->acquireRunLock();
        try {
            $this->checkResources();
            $this->deferred = [];
            $report = new RunReport();
            foreach ($this->actionFolders() as $folder) {
                $cursor = null;
                $seen = [];
                $this->logger->info('Sync       {}', [$folder]);
                do {
                    try {
                        $page = $this->client->syncFolder($folder, $cursor, 100);
                    } catch (\Throwable $error) {
                        $this->logger->error('Folder sync failed for {}: {}', [$folder, $error->getMessage()]);
                        $report->addError($folder, null, $error);
                        return $report;
                    }
                    foreach ($page->added as $mail) {
                        $identity = $mail->messageId() ?? $mail->id();
                        if (isset($seen[$mail->id()]) || isset($this->deferred[$identity])) {
                            continue;
                        }
                        $seen[$mail->id()] = true;
                        if ($this->blockingFlag($mail) !== null) {
                            $report->skipped++;
                            continue;
                        }
                        $this->handleMessage($mail, $folder, $dryRun, $report);
                        if ($singleRun || !$report->successful()) {
                            return $report;
                        }
                    }
                    $cursor = $page->nextCursor;
                } while ($page->hasMore);
            }
            return $report;
        } finally {
            $this->releaseRunLock();
        }
    }

    /**
     * Explicitly reprocess one actual IMAP reference, ignoring its status flags.
     *
     * A pending delivery reservation still blocks this retry. Reconcile such a
     * delivery manually first. A completed message may deliberately produce a
     * new draft when retried; normal runs respect its processed flag.
     *
     * @throws \InvalidArgumentException For an empty or foreign message ID.
     * @example $report = $automation->runMail($mailId, dryRun: true);
     * @see MailClient::peek()
     */
    public function runMail(string $mailId, bool $dryRun = false): RunReport
    {
        if (trim($mailId) === '') {
            throw new \InvalidArgumentException('Mail ID must not be empty.');
        }
        $this->acquireRunLock();
        try {
            $this->checkResources();
            $this->deferred = [];
            $report = new RunReport();
            $mail = $this->client->peek($mailId);
            $folder = Reference::decode($mailId, $this->client->accountId())->folder;
            $this->handleMessage($mail, $folder, $dryRun, $report);
            return $report;
        } finally {
            $this->releaseRunLock();
        }
    }

    /**
     * Check address-book access, document storage and readable mail folders.
     *
     * No mail or AI is processed. ObjectStore probes are removed. CardDAV must
     * report read/write privileges. IMAP checks require readable source folders,
     * append rights for Drafts and flag rights for action folders. Unknown IMAP
     * rights are reported explicitly; this check does not create folders.
     *
     * @throws \RuntimeException For an unavailable resource or permission.
     * @example $automation->check();
     * @see self::run()
     */
    public function check(): void
    {
        $this->acquireRunLock();
        try {
            $this->checkResources();
        } finally {
            $this->releaseRunLock();
        }
    }

    private function checkResources(): void
    {
        if ($this->contactStore !== null) {
            $this->contactStore->check();
            $this->logger->info('Check      CardDAV access and document storage OK');
        }
        $this->deliveries->check();
        $this->logger->info('Check      Delivery journal read/write OK');
        $drafts = $this->client->folder(MailboxFolder::Drafts);
        $folders = array_values(array_unique([...$this->sourceFolders(), $drafts]));
        $access = $this->client->checkAccess($folders);
        foreach ($folders as $folder) {
            $rights = $access[$folder];
            if (!$rights['read']) {
                throw new \RuntimeException('IMAP read access denied for folder: ' . $folder);
            }
            $required = [];
            if ($folder === $drafts) {
                $required[] = 'append';
            }
            if (in_array($folder, $this->actionFolders(), true)) {
                $required[] = 'flags';
            }
            foreach ($required as $operation) {
                if ($rights[$operation] === false) {
                    throw new \RuntimeException(
                        'IMAP ' . $operation . ' access denied for folder: ' . $folder,
                    );
                }
                if ($rights[$operation] === null) {
                    $this->logger->warning('Check      IMAP {} rights unknown for {}: {}', [
                        $operation, $folder, $rights['reason'] ?? 'server did not report rights',
                    ]);
                }
            }
            $this->logger->info('Check      IMAP folder {} readable', [$folder]);
        }
    }

    private function acquireRunLock(): void
    {
        if ($this->lockFile === null) {
            return;
        }
        if ($this->runLock !== null) {
            throw new \LogicException('Mail automation run lock is already held.');
        }
        $directory = dirname($this->lockFile);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create mail automation lock directory: ' . $directory);
        }
        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            throw new \RuntimeException('Could not open mail automation lock file: ' . $this->lockFile);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new \RuntimeException('Another mail automation process is already running: ' . $this->lockFile);
        }
        $this->runLock = $handle;
    }

    private function releaseRunLock(): void
    {
        if ($this->runLock !== null) {
            flock($this->runLock, LOCK_UN);
            fclose($this->runLock);
            $this->runLock = null;
        }
    }

    private function handleMessage(Email $mail, string $folder, bool $dryRun, RunReport $report): void
    {
        $own = strtolower($this->client->fromAddress()->getAddress());
        $direction = count($mail->from()) === 1
            && strtolower($mail->from()[0]->getAddress()) === $own ? 'outgoing' : 'incoming';
        $started = hrtime(true);
        $log = $this->beginMessage($mail, $folder, $direction, $report);
        $status = 'ERROR';
        try {
            $this->deliveries->assertAvailable($mail);
            $this->contactStore?->begin();
            try {
                $status = $this->processMessage($mail, $folder, $direction, $dryRun, $report, $log);
            } finally {
                $this->contactStore?->end();
            }
        } catch (\Throwable $error) {
            $senders = array_map(static fn ($address): string => $address->getAddress(), $mail->from());
            $messageError = new \RuntimeException(sprintf(
                'Message processing failed: %s Processing context: operation="process %s message", folder="%s", message-id="%s", from="%s", date="%s", subject="%s".',
                $error->getMessage(), $direction, $folder, $mail->messageId() ?? $mail->id() ?? 'unknown',
                $senders === [] ? 'unknown' : implode(', ', $senders),
                $mail->date()?->format(DATE_ATOM) ?? 'unknown', $mail->subject(),
            ), previous: $error);
            $log->error('Message processing failed: {}', [$error->getMessage(), 'exception' => $messageError]);
            if (!$dryRun) {
                try {
                    $this->client->addFlag($mail, $this->automationFlags['error']);
                } catch (\Throwable $flagError) {
                    $log->error('Marking failed message {} with error flag failed: {}', [
                        $mail->id(), $flagError->getMessage(), 'exception' => $flagError,
                    ]);
                }
            }
            $report->addError($folder, $mail->messageId(), $messageError);
        } finally {
            $this->finishMessage($log, $status, $started);
        }
    }

    private function processMessage(
        Email $mail,
        string $folder,
        string $direction,
        bool $dryRun,
        RunReport $report,
        PhoreLogger $log,
    ): string {
        // Der Kontakt wird ausschließlich über seine bestätigten Adressen gefunden.
        $contact = null;
        $ambiguous = false;
        $addresses = $direction === 'incoming'
            ? $mail->from() : [...$mail->to(), ...$mail->cc(), ...$mail->bcc()];
        $own = strtolower($this->client->fromAddress()->getAddress());
        $external = [];
        foreach ($addresses as $address) {
            $email = strtolower($address->getAddress());
            if ($email !== $own) {
                $external[$email] = true;
            }
        }
        if ($direction === 'incoming' && count($mail->from()) !== 1) {
            $ambiguous = true;
        } elseif ($this->contactStore !== null) {
            $matches = [];
            $unknown = false;
            foreach (array_keys($external) as $email) {
                $found = $this->contactStore->findByEmail($email);
                if ($found === null) {
                    $unknown = true;
                } else {
                    $matches[$found->id] = $found;
                }
            }
            $ambiguous = count($matches) > 1 || ($unknown && $matches !== []);
            $contact = !$ambiguous && count($matches) === 1 ? reset($matches) : null;
        }
        $log->info('Contact    {}', [$ambiguous ? 'ambiguous' : ($contact === null ? 'unknown' : 'known_address')]);
        $historyFolders = $this->sourceFolders();
        $context = new MailContext(
            mail: $mail, folder: $folder, direction: $direction, contact: $contact,
            logger: $log, dryRun: $dryRun, client: $this->client,
            contacts: $this->contactStore === null ? null : new Contacts($this->contactStore),
            contactAmbiguous: $ambiguous, historyFolders: $historyFolders,
        );

        $actions = null;
        foreach ($this->rulesFor($folder) as $rule) {
            $context->logger = $log->scope('automation')->withContext(['automationId' => $rule->id]);
            if (!$rule->active || ($rule->flag !== null && !$context->hasFlag($rule->flag))) {
                continue;
            }
            $context->logger->debug('Evaluate automation {}', [$rule->id]);
            if (!(($rule->matches)($mail, $context))) {
                continue;
            }
            $result = ($rule->handle)($mail, $context);
            if (!$result instanceof MailAction) {
                throw new \UnexpectedValueException('Automation handlers must return MailAction: ' . $rule->id);
            }
            if ($result->isPass()) {
                continue;
            }
            $actions = $result;
            if (!$context->routingEvaluated) {
                $log->info('Routing    {}', [$rule->id]);
            }
            break;
        }
        if ($actions === null && $ambiguous) {
            $actions = MailActions::actionRequired();
        }
        if ($actions === null) {
            $report->skipped++;
            $report->unmatched++;
            if (!$context->routingEvaluated) {
                $log->info('Routing    No matching action');
            }
            return 'NO MATCH';
        }

        $final = $mail;
        $reprocess = false;
        $delivery = false;
        $draftsBefore = $report->draftsCreated;
        if (!$actions->isActionRequired()) {
            // Reservierung vor CardDAV-Commit und Delivery: ein Abbruch wird sichtbar.
            $delivery = $this->executor->hasDelivery($actions);
            if ($delivery && $mail->messageId() === null) {
                foreach ($actions->items() as $item) {
                    if (in_array($item['type'], ['moveTo', 'moveToRaw'], true)) {
                        throw new \InvalidArgumentException(
                            'Delivery combined with a move requires an RFC Message-ID for crash-safe retries: ' . $mail->id(),
                        );
                    }
                }
            }
            if (!$dryRun && $delivery) {
                $this->deliveries->reserve($mail);
            }
            if ($dryRun) {
                foreach ($this->contactStore?->changes() ?? [] as $change) {
                    $log->info('DRY RUN contact {}: fields={}, status={} -> {}, objects={}', [
                        $change['uid'], implode(', ', $change['fields']),
                        $change['statusBefore'] ?? '(new)', $change['statusAfter'], $change['objectChanges'],
                    ]);
                }
            } else {
                $this->contactStore?->commit();
            }
            if (!$actions->isComplete()) {
                [$final, $reprocess] = $this->executor->execute(
                    $final, $actions, $context->logger->scope('actions'),
                    $report, $dryRun, $this->actionFolders(),
                );
            }
        }
        if (!$dryRun) {
            $clearFlags = $actions->isActionRequired()
                ? ['processed', 'error']
                : ($reprocess ? array_keys($this->automationFlags) : ['error', 'actionRequired']);
            foreach ($clearFlags as $name) {
                if (in_array($this->automationFlags[$name], $final->flags(), true)) {
                    $final = $this->client->removeFlag($final, $this->automationFlags[$name]);
                }
            }
            if ($actions->isActionRequired()) {
                $final = $this->client->addFlag($final, $this->automationFlags['actionRequired']);
            } elseif (!$reprocess) {
                $final = $this->client->addFlag($final, $this->automationFlags['processed']);
            }
            if ($delivery) {
                $this->deliveries->release($mail);
            }
        }
        if ($reprocess) {
            $this->deferred[$final->messageId() ?? $final->id()] = true;
        }
        $report->processed++;
        if ($dryRun) {
            $report->previewed++;
            return 'DRY RUN';
        }
        if ($actions->isActionRequired()) {
            $report->actionRequired++;
            if ($context->routingEvaluated && $context->selectedAction === null) {
                $report->unmatched++;
            }
            return 'ACTION REQUIRED';
        }
        return $reprocess ? 'REPROCESS'
            : ($report->draftsCreated > $draftsBefore ? 'DRAFT CREATED' : 'PROCESSED');
    }

    private function blockingFlag(Email $mail): ?string
    {
        foreach ($this->automationFlags as $flag) {
            if (in_array($flag, $mail->flags(), true)) {
                return $flag;
            }
        }
        return null;
    }

    /** @return list<string> Source folders, including archives without their own actions. */
    private function sourceFolders(): array
    {
        return array_values(array_unique([
            $this->sentFolder, $this->inboxFolder, ...$this->historyFolders,
            ...array_values($this->client->managedFolders()), ...$this->actionFolders(),
        ]));
    }

    /** @return list<string> Registered source folders in deterministic run order. */
    private function actionFolders(): array
    {
        $registered = [];
        foreach ($this->rules as $rule) {
            if ($rule->active) {
                $registered[$this->resolveFolder($rule->folder)] = true;
            }
        }
        return array_values(array_filter(
            array_unique([$this->sentFolder, $this->inboxFolder, ...array_keys($registered)]),
            static fn (string $folder): bool => isset($registered[$folder]),
        ));
    }

    /** @return list<Rule> */
    private function rulesFor(string $folder): array
    {
        $rules = array_values(array_filter(
            $this->rules, fn (Rule $rule): bool => $this->resolveFolder($rule->folder) === $folder,
        ));
        usort($rules, static fn (Rule $a, Rule $b): int => $b->priority <=> $a->priority ?: $a->order <=> $b->order);
        return $rules;
    }

    private function resolveFolder(Folder|string $folder): string
    {
        return $folder instanceof Folder ? $folder->resolve($this->client) : $folder;
    }
    private function beginMessage(Email $mail, string $folder, string $direction, RunReport $report): PhoreLogger
    {
        $log = $this->logger->scope('message')->withContext([
            'mailNumber' => ++$report->attempted,
            'messageId' => $mail->messageId() ?? $mail->id() ?? 'unknown',
            'folder' => $folder,
            'direction' => $direction,
        ]);
        $log->info('MAIL #{mailNumber} | {folder} | {mailDate} | {from} | {subject}', [
            'mailEvent' => 'start',
            'mailDate' => $mail->date()?->format('d.m.Y H:i') ?? 'unknown date',
            'from' => implode(', ', array_map(
                static fn ($address): string => $address->getAddress(), $mail->from(),
            )),
            'subject' => $mail->subject(),
        ]);
        return $log;
    }

    private function finishMessage(PhoreLogger $log, string $status, int $started): void
    {
        $log->log($status === 'ERROR' ? 'error' : 'info', 'RESULT {status} | {duration:dec=2}s', [
            'mailEvent' => 'end',
            'status' => $status,
            'duration' => (hrtime(true) - $started) / 1e9,
        ]);
    }

}
