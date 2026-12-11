<?php
declare(strict_types=1);
namespace Lack\MailAutomation;

use DateTimeImmutable;
use Phore\Log\PhoreLogger;
use Phore\MailClient\Email;
use Phore\MailClient\MailClient;
use Lack\MailAutomation\Contact\ContactData;
use Lack\MailAutomation\Contact\ContactStorage;

interface ContactResolver
{
    public function bind(MailClient $client, AutomationStorage $storage): void;
    public function resolve(Email $mail): ContactResolution;
}

interface DraftSender
{
    public function send(Email $draft): void;
}

enum ContactResolutionStatus: string
{
    case Unknown = 'unknown';
    case KnownAddress = 'known_address';
    case ContactCreated = 'contact_created';
    case AliasAdded = 'alias_added';
    case AliasReview = 'alias_review';
    case Conflict = 'conflict';
    case OutgoingMissing = 'outgoing_missing';
}

final readonly class MatchedOutgoing
{
    public function __construct(
        public string $messageId,
        public string $recipientEmail,
        public string $folder,
        public string $serverId,
    ) {}
}

final readonly class ContactResolution
{
    public function __construct(
        public ContactResolutionStatus $status,
        public ?Contact $contact = null,
        public bool $aliasAdded = false,
        public ?MatchedOutgoing $matchedOutgoing = null,
    ) {}

    public function needsReview(): bool
    { return in_array($this->status, [ContactResolutionStatus::Conflict, ContactResolutionStatus::OutgoingMissing, ContactResolutionStatus::AliasReview], true); }

    public function isConflict(): bool
    { return $this->status === ContactResolutionStatus::Conflict; }
}

final class MetadataBag
{
    public function __construct(
        private AutomationStorage $storage,
        private string $scope,
        private string $scopeId,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    { return $this->storage->metadataGet($this->scope, $this->scopeId, $key, $default); }

    public function set(string $key, mixed $value): void
    { $this->storage->metadataSet($this->scope, $this->scopeId, $key, $value); }

    public function all(): array
    { return $this->storage->metadataAll($this->scope, $this->scopeId); }

    public function typed(string $class): object
    { return new $class($this); }
}

final class TagBag
{
    public function __construct(
        private AutomationStorage $storage,
        private string $scope,
        private string $scopeId,
    ) {}

    public function set(string $name, ?string $value = null): void
    { $this->storage->tagSet($this->scope, $this->scopeId, $name, $value); }

    public function has(string $name, ?string $value = null): bool
    { return $this->storage->tagHas($this->scope, $this->scopeId, $name, $value); }

    public function value(string $name): ?string
    { return $this->storage->tagValue($this->scope, $this->scopeId, $name); }

    public function remove(string $name): void
    { $this->storage->tagRemove($this->scope, $this->scopeId, $name); }

    public function all(): array
    { return $this->storage->tagAll($this->scope, $this->scopeId); }
}

enum HistoryFilterResult
{
    case Match;
    case NoMatch;
    case Stop;
}

final class HistoryFilter
{
    private function __construct(private \Closure $evaluate) {}

    public static function callback(callable $evaluate): self
    { return new self(\Closure::fromCallable($evaluate)); }

    public static function tag(string $name, ?string $value = null): self
    {
        return new self(static fn(MailHistoryEntry $entry): HistoryFilterResult =>
            $entry->hasTag($name, $value) ? HistoryFilterResult::Match : HistoryFilterResult::NoMatch
        );
    }

    public static function subjectContains(string $subject): self
    {
        if ($subject === '') { throw new \InvalidArgumentException('Subject filter must not be empty.'); }
        return new self(static fn(MailHistoryEntry $entry): HistoryFilterResult =>
            str_contains($entry->subject, $subject) ? HistoryFilterResult::Match : HistoryFilterResult::NoMatch
        );
    }

    public static function from(DateTimeImmutable $from): self
    {
        return new self(static fn(MailHistoryEntry $entry): HistoryFilterResult =>
            $entry->sortDate() < $from ? HistoryFilterResult::Stop : HistoryFilterResult::Match
        );
    }

    public static function to(DateTimeImmutable $to): self
    {
        return new self(static fn(MailHistoryEntry $entry): HistoryFilterResult =>
            $entry->sortDate() > $to ? HistoryFilterResult::NoMatch : HistoryFilterResult::Match
        );
    }

    public function evaluate(MailHistoryEntry $entry): HistoryFilterResult
    {
        $result = ($this->evaluate)($entry);
        if (!$result instanceof HistoryFilterResult) {
            throw new \UnexpectedValueException('History filter callbacks must return HistoryFilterResult.');
        }
        return $result;
    }
}

final readonly class ContactAlias
{
    public function __construct(
        public string $email,
        public ?string $name,
        public string $source,
    ) {}
}

final class MailHistoryEntry
{
    private TagBag $tagBag;

    public function __construct(
        public readonly int $id,
        private AutomationStorage $storage,
        public readonly ?string $messageId,
        public readonly string $direction,
        public readonly string $folder,
        public readonly ?string $serverId,
        public readonly string $subject,
        public readonly ?DateTimeImmutable $date,
        public readonly DateTimeImmutable $observedAt,
        string $tagScopeId,
    ) {
        $this->tagBag = new TagBag($storage, 'message', $tagScopeId);
    }

    public function sortDate(): DateTimeImmutable
    { return $this->date ?? $this->observedAt; }

    public function setTag(string $name, ?string $value = null): void
    { $this->tagBag->set($name, $value); }

    public function hasTag(string $name, ?string $value = null): bool
    { return $this->tagBag->has($name, $value); }

    public function getTagValue(string $name): ?string
    { return $this->tagBag->value($name); }

    public function removeTag(string $name): void
    { $this->tagBag->remove($name); }

    public function tags(): array
    { return $this->tagBag->all(); }
}

final class Contact
{
    public string $name;
    public string $primaryEmail;
    /** @var list<ContactAlias> */
    public array $aliases;
    public readonly MetadataBag $metadata;
    private TagBag $tagBag;

    public function __construct(
        public readonly string $id,
        private AutomationStorage $storage,
        string $name,
        string $primaryEmail,
        array $aliases,
        private readonly ?ContactData $data = null,
        private readonly ?ContactStorage $objectStorage = null,
    ) {
        $this->name = $name;
        $this->primaryEmail = $primaryEmail;
        $this->aliases = $aliases;
        $this->metadata = new MetadataBag($storage, 'contact', $id);
        $this->tagBag = new TagBag($storage, 'contact', $id);
    }

    /**
     * The contact's typed CardDAV data. Changes are staged until the action
     * succeeds. Do not retain the object beyond the current mail.
     *
     * @example $contact->getData()->automationEnabled = true;
     * @see self::getStorage()
     */
    public function getData(): ContactData
    {
        return $this->data ?? throw new \LogicException('Contact DTO requires CardDAV configuration.');
    }

    /**
     * Object storage scoped to this contact UID, with staged writes/deletions.
     *
     * @example $contact->getStorage()->write('cv.pdf', $bytes);
     * @see self::getData()
     */
    public function getStorage(): ContactStorage
    {
        return $this->objectStorage
            ?? throw new \LogicException('Contact storage requires CardDAV configuration.');
    }

    public function setName(string $name): void
    { $this->storage->contactSetName($this->id, $name); $this->name = $name; }

    public function addAlias(string $email, ?string $name = null, string $source = 'manual'): ContactAlias
    {
        $alias = $this->storage->contactAddAlias($this->id, $email, $name, $source);
        $this->refresh();
        return $alias;
    }

    public function setAliasName(string $email, ?string $name): void
    { $this->storage->contactSetAliasName($this->id, $email, $name); $this->refresh(); }

    public function setPrimaryEmail(string $email): void
    { $this->storage->contactSetPrimaryEmail($this->id, $email); $this->primaryEmail = strtolower($email); }

    public function removeAlias(string $email): void
    { $this->storage->contactRemoveAlias($this->id, $email); $this->refresh(); }

    public function setTag(string $name, ?string $value = null): void
    { $this->tagBag->set($name, $value); }

    public function hasTag(string $name, ?string $value = null): bool
    { return $this->tagBag->has($name, $value); }

    public function getTagValue(string $name): ?string
    { return $this->tagBag->value($name); }

    public function removeTag(string $name): void
    { $this->tagBag->remove($name); }

    public function tags(): array
    { return $this->tagBag->all(); }

    /** @return iterable<MailHistoryEntry> Newest matching messages first. */
    public function mailHistory(int $limit = 0, HistoryFilter ...$filters): iterable
    {
        if ($limit < 0) { throw new \InvalidArgumentException('History limit must be zero or greater.'); }
        $matched = 0;
        foreach ($this->storage->historyForContact($this->id) as $entry) {
            foreach ($filters as $filter) {
                $result = $filter->evaluate($entry);
                if ($result === HistoryFilterResult::Stop) { return; }
                if ($result === HistoryFilterResult::NoMatch) { continue 2; }
            }
            yield $entry;
            $matched++;
            if ($limit > 0 && $matched >= $limit) { return; }
        }
    }

    private function refresh(): void
    {
        $fresh = $this->storage->contacts()->findById($this->id);
        if ($fresh === null) { throw new \RuntimeException('Contact disappeared.'); }
        if ($this->data !== null) {
            $this->name = $this->data->name;
            $this->primaryEmail = $this->data->emailAddresses[0] ?? '';
            $this->aliases = array_map(
                static fn(string $email): ContactAlias => new ContactAlias($email, null, 'carddav'),
                $this->data->emailAddresses,
            );
            return;
        }
        $this->name = $fresh->name;
        $this->primaryEmail = $fresh->primaryEmail;
        $this->aliases = $fresh->aliases;
    }
}

final class Contacts implements \IteratorAggregate
{
    public function __construct(private AutomationStorage $storage) {}

    public function findByEmail(string $email): ?Contact
    { return $this->storage->contactFindByEmail($email); }

    public function findById(string $id): ?Contact
    { return $this->storage->contactFindById($id); }

    public function create(string $email, ?string $name = null, string $source = 'manual'): Contact
    { return $this->storage->contactCreate($email, $name, $source); }

    public function all(): iterable
    { return $this->storage->contactAll(); }

    public function getIterator(): \Traversable
    { yield from $this->storage->contactAll(); }
}

final class MailHistoryStore
{
    public function __construct(private AutomationStorage $storage) {}
    public function forContact(string $contactId): iterable
    { return $this->storage->historyForContact($contactId); }
}

final readonly class MailThread
{
    /** @param list<Email> $items */
    public function __construct(private array $items) {}
    public function messages(): array { return $this->items; }
}

final readonly class MailboxContext
{
    public Contacts $contacts;
    public MailHistoryStore $mailHistory;
    public MetadataBag $metadata;

    public function __construct(public MailClient $client, public AutomationStorage $storage)
    {
        $this->contacts = $storage->contacts();
        $this->mailHistory = new MailHistoryStore($storage);
        $this->metadata = new MetadataBag($storage, 'mailbox', $client->accountId());
    }
}

final class MailContext
{
    public readonly MetadataBag $metadata;
    public readonly MailboxContext $mailbox;
    public readonly MailThread $thread;
    /** @var array<string,Contact|null> */
    public array $recipientContacts = [];
    /** Semantic routing result, also available when dry-run returns pass(). */
    public ?string $selectedAction = null;
    public bool $routingEvaluated = false;
    private TagBag $tagBag;

    public function __construct(
        public readonly Email $mail,
        public readonly string $folder,
        public readonly string $direction,
        public ?Contact $contact,
        public readonly ContactResolution $contactResolution,
        public PhoreLogger $logger,
        public readonly bool $dryRun,
        private AutomationStorage $storage,
        private MailClient $client,
        public readonly ?Content\AiMail $mailContent = null,
    ) {
        $scopeId = $mail->messageId() ?? $mail->id() ?? 'object:' . spl_object_id($mail);
        $this->metadata = new MetadataBag($storage, 'message', $scopeId);
        $this->tagBag = new TagBag($storage, 'message', $scopeId);
        $this->mailbox = new MailboxContext($client, $storage);
        $this->thread = new MailThread([$mail]);
        if ($direction === 'outgoing') {
            foreach ([...$mail->to(), ...$mail->cc(), ...$mail->bcc()] as $address) {
                if ($client->fromAddress() !== null && $address->getAddress() === $client->fromAddress()->getAddress()) { continue; }
                $this->recipientContacts[$address->getAddress()] = $storage->contacts()->findByEmail($address->getAddress());
            }
        }
    }

    public function hasFlag(string $flag): bool
    { return in_array($flag, $this->mail->flags(), true); }

    public function setTag(string $name, ?string $value = null): void
    { $this->tagBag->set($name, $value); }

    public function hasTag(string $name, ?string $value = null): bool
    { return $this->tagBag->has($name, $value); }

    public function getTagValue(string $name): ?string
    { return $this->tagBag->value($name); }

    public function removeTag(string $name): void
    { $this->tagBag->remove($name); }

    public function tags(): array
    { return $this->tagBag->all(); }

    /**
     * Find or stage a contact and associate it with the current action.
     * The application must validate a lead address before calling this method.
     *
     * @example $contact = $context->createContact('lead@example.org', 'Anna');
     * @see Contact::getData()
     */
    public function createContact(string $email, ?string $name = null): Contact
    {
        return $this->contact = $this->mailbox->contacts->create($email, $name);
    }

    public function createContactForRecipient(?string $email = null): Contact
    {
        if ($this->direction !== 'outgoing') { throw new \LogicException('Recipient contact creation is outgoing-only.'); }
        if ($email === null) {
            if (count($this->recipientContacts) !== 1) { throw new \InvalidArgumentException('Specify one actual external recipient.'); }
            $email = array_key_first($this->recipientContacts);
        }
        if (!array_key_exists($email, $this->recipientContacts)) { throw new \InvalidArgumentException('Recipient is not part of this outgoing message.'); }
        $known = $this->recipientContacts[$email];
        if ($known !== null) { return $known; }
        $contact = $this->storage->contacts()->create($email, source: 'sent_folder');
        $this->recipientContacts[$email] = $contact;
        return $contact;
    }
}
