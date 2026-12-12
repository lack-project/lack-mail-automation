<?php
declare(strict_types=1);
namespace Lack\MailAutomation;

use Lack\MailAutomation\Attributes\OnFolderAutomation;
use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\Content\AiMailDraft;
use Lack\MailAutomation\Contact\CardDavContactStore;
use PDO;
use Phore\Log\PhoreLogger;
use Phore\MailClient\Email;
use Phore\MailClient\MailboxConfig;
use Phore\MailClient\MailClient;

final readonly class Rule
{
    public function __construct(
        public Folder|string $folder,
        public \Closure $matches,
        public \Closure $handle,
        public int $priority,
        public string $id,
        public bool $active,
        public ?string $flag,
        public int $order,
    ) {}
}

final class FolderRegistration
{
    public function __construct(private MailAutomation $automation, private Folder|string $folder) {}

    public function addAutomation(
        callable $matches,
        callable $handle,
        int $priority = 0,
        ?string $automationId = null,
        bool $active = true,
    ): MailAutomation {
        $this->automation->register($this->folder, $matches, $handle, $priority, $automationId, $active);
        return $this->automation;
    }
}

final class MailAutomation
{
    public const DEFAULT_AUTOMATION_FLAGS = [
        'processed' => 'lack_processed',
        'error' => 'lack_error',
        'actionRequired' => 'lack_action_required',
    ];

    private AutomationStorage $storage;
    private ContactResolver $resolver;
    private PhoreLogger $logger;
    /** @var array{processed:string,error:string,actionRequired:string} */
    private array $automationFlags;
    /** @var list<Rule> */
    private array $rules = [];
    /** @var array<string,true> */
    private array $ruleIds = [];
    /** @var array<string,true> Message-IDs handed off for the next run. */
    private array $deferred = [];
    private int $order = 0;
    private string $inboxFolder;
    private string $sentFolder;
    private ?string $lockFile = null;
    /** @var resource|null */
    private $runLock = null;

    public function __construct(
        private MailClient $client,
        PDO|AutomationStorage|string $storage,
        ?ContactResolver $contactResolver = null,
        private ?DraftSender $sender = null,
        ?PhoreLogger $logger = null,
        private ?Analysis\MailAnalyzer $mailAnalyzer = null,
        Folder|string $inboxFolder = Folder::Inbox,
        Folder|string $sentFolder = Folder::Sent,
        private ?CardDavContactStore $contactStore = null,
    ) {
        $this->logger = ($logger ?? PhoreLogger::GetInstance())->scope('mailAutomation');
        $this->inboxFolder = $this->resolveFolder($inboxFolder);
        $this->sentFolder = $this->resolveFolder($sentFolder);
        $this->automationFlags = array_replace(self::DEFAULT_AUTOMATION_FLAGS, $client->automationFlags());
        if (is_string($storage)) {
            if ($storage === '') { throw new \InvalidArgumentException('SQLite storage path must not be empty.'); }
            $storage = new PDO('sqlite:' . $storage);
        }
        if ($contactStore !== null && !$storage instanceof PDO) {
            throw new \InvalidArgumentException('CardDAV requires the engine-owned SQLite technical store.');
        }
        $this->storage = $storage instanceof PDO ? new SqliteStorage($storage, $contactStore) : $storage;
        $this->storage->bindAccount($client->accountId());
        if ($client->fromAddress() === null) { throw new \InvalidArgumentException('Mail automation requires a configured From address.'); }
        $this->resolver = $contactResolver ?? new ReplyContactResolver();
        $this->resolver->bind($client, $this->storage);
        $this->logger->debug('Initialized mail automation for account {}', [$client->accountId()]);
    }

    /**
     * Build the standard automation runtime from one application config.
     *
     * This method owns mailbox connection, analyzer setup, SQLite directory,
     * action discovery and the process lock. Mailbox folders and automation
     * flags are taken from phore/mail-client's MailboxConfig.
     *
     * @param MailAutomationConfig $config Application bootstrap configuration.
     * @return self Ready-to-run automation.
     *
     * @example $automation = MailAutomation::fromConfig($config);
     * @see MailAutomationConfig
     */
    public static function fromConfig(MailAutomationConfig $config): self
    {
        $mailbox = is_string($config->mailbox)
            ? MailboxConfig::fromFile($config->mailbox)
            : $config->mailbox;

        $storageDirectory = dirname($config->storage);
        if (!is_dir($storageDirectory)
            && !mkdir($storageDirectory, 0775, true)
            && !is_dir($storageDirectory)) {
            throw new \RuntimeException(
                'Could not create mail automation storage directory: '
                . $storageDirectory,
            );
        }

        $automation = new self(
            client: $mailbox->connect(),
            storage: $config->storage,
            contactResolver: new ReplyContactResolver($config->threadContactPolicy),
            logger: $config->logger,
            contactStore: $config->cardDav,
            mailAnalyzer: new Analysis\MailAnalyzer(
                aiOptions: $config->aiOptions,
            ),
        );
        $automation->lockFile = $config->lockFile ?? $config->storage . '.lock';
        $automation->scanAutomations(
            $config->actionsDirectory,
            $config->actionPattern,
            aiOptions: $config->aiOptions,
            flagUnhandled: $config->flagUnhandled,
        );

        return $automation;
    }

    public function storage(): AutomationStorage { return $this->storage; }
    public function logger(): PhoreLogger { return $this->logger; }
    public function onFolder(Folder|string $folder): FolderRegistration { return new FolderRegistration($this, $folder); }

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
     * @param int $maxContextBytes Summary context byte ceiling; never silently truncated.
     * @param int $priority Priority relative to legacy folder rules.
     * @param string $automationId Unique registration group ID.
     * @throws \LogicException When no MailAnalyzer is configured.
     * @throws \InvalidArgumentException For invalid or duplicate registrations.
     * @example $automation->addMailActions([new LeadActions(), new ProfileActions()]);
     * @see Attributes\OnMailAction
     */
    public function addMailActions(
        object|array $rules,
        array $aiOptions = [],
        bool $flagUnhandled = false,
        int $maxContextBytes = 100_000,
        int $priority = 0,
        string $automationId = 'ai-mail-actions',
    ): self {
        if ($this->mailAnalyzer === null) {
            throw new \LogicException('Configure MailAutomation with mailAnalyzer before registering mail actions.');
        }
        if (trim($automationId) === '') {
            throw new \InvalidArgumentException('Mail action automationId must not be empty.');
        }
        $matcher = new Analysis\MailActionMatcher(
            $rules, $aiOptions, $flagUnhandled, $maxContextBytes,
            analyzer: $this->contactStore !== null ? $this->mailAnalyzer : null,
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
        int $maxContextBytes = 100_000,
    ): self {
        return $this->addMailActions(
            [$action],
            $aiOptions,
            $flagUnhandled,
            $maxContextBytes,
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
        int $maxContextBytes = 100_000,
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
            $maxContextBytes,
            automationId: 'ai-mail-scan:' . hash('sha256', realpath($directory) . "\0" . $pattern),
        );
    }

    /**
     * Manually synchronize Sent before Inbox, matching the standard run order.
     */
    public function scanSent(
        bool $processExistingOutgoing = false,
        bool $dryRun = false,
    ): RunReport {
        $this->beginPreview($dryRun);
        try {
            $report = new RunReport();
            $this->drainFolder($this->sentFolder, true, $processExistingOutgoing, $dryRun, $report);
            return $report;
        } finally {
            $this->endPreview($dryRun);
        }
    }

    public function scanInbox(bool $dryRun = false): RunReport
    {
        $this->beginPreview($dryRun);
        try {
            $report = new RunReport();
            $this->drainFolder($this->inboxFolder, false, false, $dryRun, $report);
            return $report;
        } finally {
            $this->endPreview($dryRun);
        }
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
     * Process the configured folders using the standard Sent -> Inbox cycle.
     *
     * Configuration-created instances acquire their process lock internally.
     * Dry-run never persists cursors/status flags or executes business actions.
     *
     * @param bool $processExistingOutgoing Process initial Sent baseline actions.
     * @param bool $dryRun Disable persistent side effects.
     * @param bool $singleRun Stop after the next unblocked message in the normal
     *     folder order, including unmatched messages. Sent history indexing
     *     without automation does not consume this limit.
     * @return RunReport Aggregated processing result.
     *
     * @example $report = $automation->run(dryRun: true);
     * @see runMail()
     */
    public function run(
        bool $processExistingOutgoing = false,
        bool $dryRun = false,
        bool $singleRun = false,
    ): RunReport {
        $this->acquireRunLock();
        $previewStarted = false;

        try {
            $this->checkResources();
            $this->beginPreview($dryRun);
            $previewStarted = $dryRun;
            $report = new RunReport();
            $this->deferred = [];
            $this->logger->debug(
                'Start run with {} registered automations',
                [count($this->rules)],
            );

            $folders = [$this->sentFolder, $this->inboxFolder];
            foreach ($this->rules as $rule) {
                $folder = $this->resolveFolder($rule->folder);
                if (!in_array($folder, $folders, true)) {
                    $folders[] = $folder;
                }
            }

            foreach ($folders as $folder) {
                $finished = $this->drainFolder(
                    $folder,
                    $folder === $this->sentFolder,
                    $processExistingOutgoing,
                    $dryRun,
                    $report,
                    $singleRun,
                );
                if ($singleRun && ($finished || !$report->successful())) {
                    break;
                }
            }

            $this->logger->debug(
                'Run finished: {} processed, {} skipped, {} indexed sent',
                [$report->processed, $report->skipped, $report->indexedSent],
            );

            return $report;
        } finally {
            try {
                $this->endPreview($previewStarted);
            } finally {
                $this->releaseRunLock();
            }
        }
    }

    /**
     * Reprocess exactly one mail-client message reference.
     *
     * Cursor state is not advanced. Existing processed/error/actionRequired
     * flags do not block the explicit retry; normal success/error flag handling
     * still applies unless dry-run is active.
     *
     * @param string $mailId Encoded phore/mail-client message reference.
     * @param bool $dryRun Disable persistent side effects.
     * @return RunReport Result for the single message.
     *
     * @example $report = $automation->runMail($id, dryRun: true);
     * @see MailClient::peek()
     */
    public function runMail(string $mailId, bool $dryRun = false): RunReport
    {
        if (trim($mailId) === '') {
            throw new \InvalidArgumentException('Mail ID must not be empty.');
        }

        $this->acquireRunLock();
        $previewStarted = false;

        try {
            $this->checkResources();
            $this->beginPreview($dryRun);
            $previewStarted = $dryRun;
            $report = new RunReport();
            $mail = $this->client->peek($mailId);
            $ownAddress = $this->client->fromAddress()?->getAddress();
            $outgoing = count($mail->from()) === 1
                && $mail->from()[0]->getAddress() === $ownAddress;
            $folder = $outgoing ? $this->sentFolder : $this->inboxFolder;
            $direction = $outgoing ? 'outgoing' : 'incoming';

            $started = hrtime(true);
            $messageLog = $this->beginMessage($mail, $folder, $direction, $report);
            $status = 'ERROR';
            try {
                if ($outgoing) {
                    $this->indexSent($mail, $folder, $report);
                }

                try {
                    $status = $this->processMessage(
                        $mail,
                        $folder,
                        $direction,
                        $dryRun,
                        $report,
                        ignoreBlockingFlags: true,
                        messageLog: $messageLog,
                    );
                } catch (\Throwable $error) {
                    $messageLog->error('Message processing failed: {}', [
                        $error->getMessage(), 'exception' => $error,
                    ]);
                    if (!$dryRun) {
                        $this->client->addFlag(
                            $mail,
                            $this->automationFlags['error'],
                        );
                    }
                    $report->addError($folder, $mail->messageId(), $error);
                }
            } finally {
                $this->finishMessage($messageLog, $status, $started);
            }

            return $report;
        } finally {
            try {
                $this->endPreview($previewStarted);
            } finally {
                $this->releaseRunLock();
            }
        }
    }

    /**
     * Check required data sources before processing any mail or invoking AI.
     *
     * Uses the same process lock and checks as run(). CardDAV checks are read-only;
     * SQLite rolls back its probe and ObjectStore removes a random technical object.
     * IMAP folder access is checked without changing flags or consumer cursors.
     * The current mail-client API cannot verify IMAP APPEND/STORE permissions.
     *
     * @throws \RuntimeException If a required resource or permission check fails.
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
        $log = $this->logger->scope('check');
        if ($this->storage instanceof SqliteStorage) {
            $this->storage->check();
            $log->info('Check      SQLite read/write OK');
        }
        if ($this->contactStore !== null) {
            $this->contactStore->check();
            $log->info('Check      CardDAV access and document storage OK');
        }

        // Nur konfigurierte Quellen prüfen; der normale Sync behält seine Cursor.
        $folders = [$this->sentFolder, $this->inboxFolder, ...array_values($this->client->managedFolders())];
        if ($this->contactStore !== null || $this->mailAnalyzer !== null) {
            $folders[] = $this->client->folder(\Phore\MailClient\MailboxFolder::Drafts);
        }
        foreach ($this->rules as $rule) {
            if ($rule->active) {
                $folders[] = $this->resolveFolder($rule->folder);
            }
        }
        foreach (array_unique($folders) as $folder) {
            $this->client->syncFolder($folder, $this->storage->cursor($folder), 1);
            $log->info('Check      IMAP folder {} readable', [$folder]);
        }
        $log->debug('IMAP APPEND/STORE rights are checked only by actual operations; mail-client has no rights API.');
    }

    private function beginPreview(bool $dryRun): void
    {
        if (!$dryRun) {
            return;
        }
        if (!$this->storage instanceof SqliteStorage) {
            throw new \LogicException('Dry-run requires a rollback-capable technical store.');
        }
        $this->mailAnalyzer?->resetPreviewHistory();
        $this->storage->beginPreview();
    }

    private function endPreview(bool $dryRun): void
    {
        if ($dryRun && $this->storage instanceof SqliteStorage) {
            $this->storage->endPreview();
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

        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            throw new \RuntimeException(
                'Could not open mail automation lock file: ' . $this->lockFile,
            );
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new \RuntimeException(
                'Another mail automation process is already running: '
                . $this->lockFile,
            );
        }

        $this->runLock = $handle;
    }

    private function releaseRunLock(): void
    {
        if ($this->runLock === null) {
            return;
        }

        flock($this->runLock, LOCK_UN);
        fclose($this->runLock);
        $this->runLock = null;
    }

    private function drainFolder(
        string $folder,
        bool $isSent,
        bool $processExistingOutgoing,
        bool $dryRun,
        RunReport $report,
        bool $singleRun = false,
    ): bool
    {
        $log = $this->logger->scope('sync')->withContext(['folder' => $folder]);
        $cursor = $this->storage->cursor($folder);
        $baselineSent = $isSent && $cursor === null && !$processExistingOutgoing;
        // Sent-Verlauf ohne Actions vollständig synchronisieren. Einzelne Events
        // erlauben einen sicheren Cursor-Checkpoint nach genau einer Nachricht.
        $singleMessagePage = $singleRun && !$baselineSent
            && (!$isSent || $this->rulesFor($folder) !== []);
        $log->info('Sync       {}', [$folder]);
        $log->debug('Start folder sync with cursor {}', [$cursor]);
        do {
            $stopAfterPage = false;
            try {
                $changes = $this->client->syncFolder($folder, $cursor, $singleMessagePage ? 1 : 100);
                $log->debug('Fetched {} added messages and {} flag changes', [count($changes->added), count($changes->flagsChanged)]);
                if (!$singleMessagePage) {
                    $log->info('{}: {} new messages, {} flag changes', [
                        $folder, count($changes->added), count($changes->flagsChanged),
                    ]);
                }
            } catch (\Throwable $error) {
                $log->error('Folder sync failed: {}', [$error->getMessage(), 'exception' => $error]);
                $report->addError($folder, null, $error);
                return false;
            }

            $messages = $changes->added;
            foreach ($changes->flagsChanged as $change) {
                try { $messages[] = $this->client->peek($change->id); }
                catch (\Throwable $error) {
                    $log->error('Loading changed message failed: {}', [$error->getMessage(), 'exception' => $error]);
                    $report->addError($folder, null, $error);
                    return false;
                }
            }

            foreach ($messages as $mail) {
                if ($mail->messageId() !== null && isset($this->deferred[$mail->messageId()])) {
                    $log->debug('Stop folder sync for deferred message {}', [$mail->messageId()]);
                    return false;
                }
                $direction = $isSent ? 'outgoing' : 'incoming';
                $messageLog = null;
                $started = hrtime(true);
                $status = 'ERROR';
                if (!$baselineSent && $this->blockingFlag($mail) === null
                    && (!$isSent || $this->rulesFor($folder) !== [])) {
                    $messageLog = $this->beginMessage($mail, $folder, $direction, $report);
                }
                try {
                    if ($isSent) { $this->indexSent($mail, $folder, $report); }
                    // Fehler/manuelle Sperren verhindern auch wiederholte AI-Aufrufe.
                    if (in_array($this->automationFlags['error'], $mail->flags(), true)
                        || in_array($this->automationFlags['actionRequired'], $mail->flags(), true)) {
                        $report->skipped++;
                        continue;
                    }
                    // Ohne Action trotzdem den beobachteten Bestand indexieren.
                    // Aktive Nachrichten werden erst nach der Kontaktauflösung analysiert.
                    if ($baselineSent || $this->blockingFlag($mail) !== null) {
                        $this->mailAnalyzer?->withDefaultLogger($messageLog ?? $log)->analyze(
                            $mail, $this->client, $this->storage, $direction, persist: !$dryRun,
                        );
                    }
                    if ($baselineSent) {
                        if ($this->blockingFlag($mail) !== null) {
                            $report->skipped++;
                            continue;
                        }
                        if (!$dryRun) {
                            try {
                                $this->client->addFlag($mail, $this->automationFlags['processed']);
                                $log->debug('Baseline sent message marked processed without automation');
                            } catch (\Throwable $error) {
                                $log->error('Marking baseline sent message failed: {}', [$error->getMessage(), 'exception' => $error]);
                                $report->addError($folder,$mail->messageId(),$error);
                                return false;
                            }
                        }
                        $report->skipped++;
                        continue;
                    }
                    if ($singleMessagePage && $this->blockingFlag($mail) === null) {
                        $stopAfterPage = true;
                    }
                    $status = $this->processMessage(
                        $mail, $folder, $direction, $dryRun, $report,
                        messageLog: $messageLog,
                    );
                } catch (\Throwable $error) {
                    $senders = array_map(static fn($address): string => $address->getAddress(), $mail->from());
                    $messageError = new \RuntimeException(sprintf(
                        'Message processing failed: %s Processing context: operation="process %s message", folder="%s", message-id="%s", from="%s", date="%s", subject="%s".',
                        $error->getMessage(),
                        $direction,
                        $folder,
                        $mail->messageId() ?? $mail->id() ?? 'unknown',
                        $senders === [] ? 'unknown' : implode(', ', $senders),
                        $mail->date()?->format(DATE_ATOM) ?? 'unknown',
                        $mail->subject(),
                    ), previous: $error);
                    ($messageLog ?? $log)->error('Message processing failed: {}', [
                        $error->getMessage(), 'exception' => $messageError,
                        'messageId' => $mail->messageId() ?? $mail->id(),
                    ]);
                    if (!$dryRun) {
                        try {
                            $this->client->addFlag($mail, $this->automationFlags['error']);
                            $log->debug('Marked failed message with error flag {}', [$this->automationFlags['error']]);
                        } catch (\Throwable $flagError) {
                            $log->error('Marking failed message with error flag failed: {}', [$flagError->getMessage(), 'exception' => $flagError]);
                        }
                    }
                    $report->addError($folder, $mail->messageId(), $messageError);
                    return false;
                } finally {
                    if ($messageLog !== null) {
                        $this->finishMessage($messageLog, $status, $started);
                    }
                }
            }

            if (!$dryRun) {
                $this->storage->saveCursor($folder, $changes->nextCursor);
                $log->debug('Saved folder cursor {}', [$changes->nextCursor]);
            }
            $cursor = $changes->nextCursor;
            if ($stopAfterPage) {
                return true;
            }
        } while ($changes->hasMore);
        return false;
    }

    private function indexSent(Email $mail, string $folder, RunReport $report): void
    {
        $own = $this->client->fromAddress()?->getAddress();
        $recipients = [];
        foreach ([...$mail->to(), ...$mail->cc(), ...$mail->bcc()] as $address) {
            if ($address->getAddress() !== $own) { $recipients[$address->getAddress()] = true; }
        }
        if (count($recipients) === 1 && count($mail->from()) === 1 && $mail->from()[0]->getAddress() === $own) {
            $this->storage->recordSent($mail, $folder, array_key_first($recipients));
            $report->indexedSent++;
            $this->logger->scope('sent')->debug('Indexed sent message {}', [$mail->messageId() ?? $mail->id() ?? 'unknown']);
        }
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

    private function processMessage(
        Email $mail,
        string $folder,
        string $direction,
        bool $dryRun,
        RunReport $report,
        bool $ignoreBlockingFlags = false,
        ?PhoreLogger $messageLog = null,
    ): string {
        $this->contactStore?->begin();
        try {
            return $this->processMessageInUnit(
                $mail, $folder, $direction, $dryRun, $report,
                $ignoreBlockingFlags, $messageLog,
            );
        } finally {
            $this->contactStore?->end();
        }
    }

    private function processMessageInUnit(
        Email $mail,
        string $folder,
        string $direction,
        bool $dryRun,
        RunReport $report,
        bool $ignoreBlockingFlags,
        ?PhoreLogger $messageLog,
    ): string
    {
        $visible = $messageLog !== null;
        $messageId = $mail->messageId() ?? $mail->id() ?? 'unknown';
        $messageLog ??= $this->logger->scope('message')->withContext([
            'messageId' => $messageId, 'folder' => $folder, 'direction' => $direction,
        ]);
        $blockingFlag = $this->blockingFlag($mail);
        if (!$ignoreBlockingFlags && $blockingFlag !== null) {
            $report->skipped++;
            $messageLog->debug('Skip message because blocking automation flag {} is set', [$blockingFlag]);
            return 'SKIPPED';
        }

        $messageLog->debug('Process message');
        if ($direction === 'incoming') {
            $resolution = $this->resolver->resolve($mail);
        } else {
            $contacts = [];
            foreach ([...$mail->to(), ...$mail->cc(), ...$mail->bcc()] as $address) {
                if ($this->client->fromAddress() !== null && $address->getAddress() === $this->client->fromAddress()->getAddress()) { continue; }
                $contacts[] = $this->storage->contacts()->findByEmail($address->getAddress());
            }
            $contact = count($contacts) === 1 ? $contacts[0] : null;
            $resolution = new ContactResolution($contact === null ? ContactResolutionStatus::Unknown : ContactResolutionStatus::KnownAddress, $contact);
        }
        $messageLog->log($visible ? 'info' : 'debug', 'Contact    {}', [$resolution->status->value]);
        // A generic mail action (e.g. a forwarded lead) does not depend on
        // sender identity. Never inject an ambiguous contact into an action.
        $reviewRequired = $this->contactStore !== null && $direction === 'incoming' && $resolution->needsReview();
        $contact = $reviewRequired ? null : $resolution->contact;
        $mailContent = $this->mailAnalyzer?->withDefaultLogger($messageLog)->analyze(
            $mail,
            $this->client,
            $this->storage,
            $direction,
            persist: !$dryRun,
            knownContactEmails: $this->contactStore !== null ? $contact?->getData()->emailAddresses : null,
        );
        $context = new MailContext($mail,$folder,$direction,$contact,
            $resolution,$messageLog,$dryRun,$this->storage,$this->client,$mailContent);
        $rules = $this->rulesFor($folder);
        $final = $mail;
        $handled = false;
        $reprocess = false;
        $actionRequired = false;
        $draftsBefore = $report->draftsCreated;

        foreach ($rules as $rule) {
            $context->logger = $messageLog->scope('automation')->withContext(['automationId' => $rule->id]);
            if (!$rule->active) {
                $context->logger->debug('Skip inactive automation {}', [$rule->id]);
                continue;
            }
            if ($rule->flag !== null && !$context->hasFlag($rule->flag)) {
                $context->logger->debug('Skip automation {} because flag {} is missing', [$rule->id, $rule->flag]);
                continue;
            }
            $context->logger->debug('Evaluate automation {}', [$rule->id]);
            if (!(($rule->matches)($mail,$context))) {
                $context->logger->debug('Automation {} did not match', [$rule->id]);
                continue;
            }
            $actions = ($rule->handle)($mail,$context);
            if (!$actions instanceof MailAction) { throw new \UnexpectedValueException('Automation handlers must return MailAction.'); }
            if ($actions->isPass()) {
                $context->logger->debug('Automation {} returned pass', [$rule->id]);
                continue;
            }
            $handled = true;
            $context->logger->debug('Automation {} matched', [$rule->id]);
            if (!$context->routingEvaluated) {
                $context->logger->info('Routing    {}', [$rule->id]);
            }
            if ($actions->isActionRequired()) {
                $actionRequired = true;
            } else {
                // Commit staged data before external delivery. An ambiguous
                // failure must be reconciled, not retried as a fresh contact.
                if ($dryRun && $this->contactStore !== null) {
                    foreach ($this->contactStore->changes() as $change) {
                        $context->logger->info('DRY RUN contact {}: fields={}, status={} -> {}, objects={}', [
                            $change['uid'], implode(', ', $change['fields']),
                            $change['statusBefore'] ?? '(new)', $change['statusAfter'], $change['objectChanges'],
                        ]);
                    }
                } else {
                    $this->contactStore?->commit();
                }
                if (!$actions->isComplete()) {
                    [$final, $reprocess] = $this->executeActions(
                        $final, $actions, $context->logger->scope('actions'), $report, $dryRun,
                    );
                }
            }
            break;
        }

        if (!$handled && $reviewRequired) {
            $handled = true;
            $actionRequired = true;
        }
        if (!$handled) {
            $report->skipped++;
            if ($dryRun && $context->selectedAction !== null) {
                $report->previewed++;
                return 'DRY RUN';
            }
            if ($visible) {
                $report->unmatched++;
                if (!$context->routingEvaluated) {
                    $messageLog->info('Routing    No matching action');
                }
            }
            $messageLog->debug('Finished message processing without matching automation');
            return 'NO MATCH';
        }
        if (!$dryRun && $actionRequired) {
            $final = $this->client->addFlag($final, $this->automationFlags['actionRequired']);
        } elseif (!$dryRun && !$reprocess) {
            $final = $this->client->addFlag($final, $this->automationFlags['processed']);
        }
        if ($reprocess && $final->messageId() !== null) { $this->deferred[$final->messageId()] = true; }
        if (!$dryRun) {
            $this->storage->recordHistory($context->contact?->id, $final, $direction, $folder);
        }
        $report->processed++;
        $messageLog->debug('Finished message processing: handled={}, reprocess={}, actionRequired={}', [$handled, $reprocess, $actionRequired]);
        if ($dryRun) {
            $report->previewed++;
            return 'DRY RUN';
        }
        if ($actionRequired) {
            $report->actionRequired++;
            if ($context->routingEvaluated && $context->selectedAction === null) {
                $report->unmatched++;
            }
            return 'ACTION REQUIRED';
        }
        if ($reprocess) {
            return 'REPROCESS';
        }
        return $report->draftsCreated > $draftsBefore ? 'DRAFT CREATED' : 'PROCESSED';
    }

    private function blockingFlag(Email $mail): ?string
    {
        foreach ($this->automationFlags as $flag) {
            if (in_array($flag, $mail->flags(), true)) { return $flag; }
        }
        return null;
    }

    private function executeActions(Email $mail, MailAction $actions, PhoreLogger $logger, RunReport $report, bool $dryRun): array
    {
        $current = $mail;
        $reprocess = false;
        foreach ($actions->items() as $item) {
            $logger->debug('Execute action {}', [$item['type']]);
            if ($dryRun) {
                $draft = match ($item['type']) {
                    'sendMail' => $item['args'][0],
                    'sendAiMailDraft', 'saveAiMailDraft' => $this->buildAiMailDraft($current, $item['args'][0]),
                    'sendReply' => $this->buildReply($current, $item['args']),
                    default => null,
                };
                if ($draft !== null) {
                    $this->saveLoggedDraft($this->previewDraft($draft), $logger, $report);
                }
                continue;
            }
            switch ($item['type']) {
                case 'persistConversationState':
                    [$scope, $key, $value] = $item['args'];
                    $scope->set($key, $value);
                    break;
                case 'addFlag':
                    $current = $this->client->addFlag($current,$item['args'][0]);
                    break;
                case 'removeFlag':
                    $current = $this->client->removeFlag($current,$item['args'][0]);
                    break;
                case 'sendAiMailDraft':
                case 'saveAiMailDraft':
                    /** @var AiMailDraft $draft */
                    $draft = $item['args'][0];
                    $outgoing = $this->buildAiMailDraft($current, $draft);
                    $this->rememberAiMailDraft($draft, $outgoing);
                    if ($item['type'] === 'saveAiMailDraft' || $this->sender === null) {
                        $this->saveLoggedDraft($outgoing, $logger, $report);
                    } else {
                        $this->sender->send($outgoing);
                        $logger->info('Action     Message sent');
                        if ($this->client->isAutomatic('answered')) {
                            $current = $this->client->markAnswered($current);
                        }
                    }
                    break;
                case 'sendMail':
                    if ($this->sender === null) {
                        $this->saveLoggedDraft($item['args'][0], $logger, $report);
                    } else {
                        $this->sender->send($item['args'][0]);
                        $logger->info('Action     Message sent');
                        if ($this->client->isAutomatic('answered')) {
                            $current = $this->client->markAnswered($current);
                        }
                    }
                    break;
                case 'sendReply':
                    $reply = $this->buildReply($current, $item['args']);
                    if ($this->sender === null) {
                        $this->saveLoggedDraft($reply, $logger, $report);
                    } else {
                        $this->sender->send($reply);
                        $logger->info('Action     Message sent');
                        if ($this->client->isAutomatic('answered')) {
                            $current = $this->client->markAnswered($current);
                        }
                    }
                    break;
                case 'moveTo':
                    [$alias,$handoff] = $item['args'];
                    $target = $this->client->managedFolder($alias);
                    $current = $this->client->moveTo($current,$target);
                    $reprocess = (bool)$handoff;
                    if ($reprocess && $this->rulesFor($target) === []) { throw new \RuntimeException('Reprocess target has no registered automation chain.'); }
                    break;
                case 'moveToRaw':
                    [$target,$handoff] = $item['args'];
                    $current = $this->client->moveTo($current,$target);
                    $reprocess = (bool)$handoff;
                    if ($reprocess && $this->rulesFor($target) === []) { throw new \RuntimeException('Reprocess target has no registered automation chain.'); }
                    break;
                default:
                    throw new \LogicException('Unknown mail action: ' . $item['type']);
            }
        }
        return [$current,$reprocess];
    }

    private function buildReply(Email $mail, array $args): Email
    {
        $reply = $this->client->reply($mail, $args[0]);
        foreach ($args[1] ?? [] as $attachment) {
            $reply = $reply->attach($attachment);
        }
        return $reply;
    }

    private function previewDraft(Email $draft): Email
    {
        $recipients = [];
        foreach (['To' => $draft->to(), 'Cc' => $draft->cc(), 'Bcc' => $draft->bcc()] as $field => $addresses) {
            $recipients[] = $field . ': ' . implode(', ', array_map(
                static fn ($address): string => $address->getAddress(), $addresses,
            ));
        }
        // New Email: no recipients, source ID or source flags.
        $preview = (new Email(subject: '[DRY RUN] ' . $draft->subject()))
            ->withSignature(false)
            ->withMarkdown("**DRY RUN - NICHT SENDEN**\n\n"
                . implode("\n\n", $recipients) . "\n\n---\n\n" . $draft->body()->markdown());
        foreach ($draft->attachments() as $attachment) {
            $preview = $preview->attach($attachment);
        }
        return $preview;
    }

    private function saveLoggedDraft(Email $draft, PhoreLogger $logger, RunReport $report): void
    {
        $this->client->saveDraft($draft);
        $report->draftsCreated++;
        $attachments = array_map(static fn ($attachment): string => $attachment->filename(), $draft->attachments());
        $logger->info('Action     Draft saved{}', [
            $attachments === [] ? '' : ' + ' . implode(', ', $attachments),
        ]);
    }

    private function buildAiMailDraft(
        Email $current,
        AiMailDraft $draft,
    ): Email {
        if ($draft->mode === AiMailDraft::MODE_REPLY) {
            $outgoing = $this->client->reply($current, $draft->getContent());
        } else {
            $recipient = $draft->recipient();
            $subject = $draft->draftSubject;
            if ($recipient === null || $recipient === [] || $subject === null || trim($subject) === '') {
                throw new \InvalidArgumentException(
                    'New and forwarded AI mail drafts require recipient and subject.',
                );
            }
            $outgoing = (new Email(to: $recipient, subject: $subject))
                ->withMarkdown($draft->getContent());
        }

        foreach ($draft->draftAttachments() as $attachment) {
            if ($attachment->fileName === null) {
                throw new \InvalidArgumentException(
                    'AI mail draft attachment requires a filename.',
                );
            }
            $outgoing = $outgoing->attach(
                \Phore\MailClient\Attachment::fromBytes(
                    $attachment->fileName,
                    $attachment->contentType,
                    $attachment->rawData,
                ),
            );
        }

        return $outgoing;
    }

    /**
     * Persist content identity until the authoritative Sent copy is observed.
     */
    private function rememberAiMailDraft(
        AiMailDraft $draft,
        Email $outgoing,
    ): void {
        $recipients = array_map(
            static fn ($address): string => strtolower($address->getAddress()),
            [...$outgoing->to(), ...$outgoing->cc(), ...$outgoing->bcc()],
        );
        sort($recipients);

        $this->storage->metadataSet(
            'ai-outbound-draft',
            $this->client->accountId(),
            $draft->getId(),
            [
                'id' => $draft->getId(),
                'aliases' => $draft->getAliases(),
                'instructions' => $draft->getInstructions(),
                'recipients' => $recipients,
                'subject' => trim($outgoing->subject()),
                'bodyHash' => hash('sha256', $outgoing->body()->text()),
                'claimedMessageId' => null,
            ],
        );
    }

    /** @return list<Rule> */
    private function rulesFor(string $folder): array
    {
        $rules = array_values(array_filter($this->rules, fn(Rule $rule): bool => $this->resolveFolder($rule->folder) === $folder));
        usort($rules, static fn(Rule $a, Rule $b): int => $b->priority <=> $a->priority ?: $a->order <=> $b->order);
        return $rules;
    }

    private function resolveFolder(Folder|string $folder): string
    { return $folder instanceof Folder ? $folder->resolve($this->client) : $folder; }
}
