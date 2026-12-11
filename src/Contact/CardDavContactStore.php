<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Contact;

use Lack\MailAutomation\AutomationStorage;
use Lack\MailAutomation\Contact;
use Lack\MailAutomation\ContactAlias;
use MStilkerich\CardDavClient\Account;
use MStilkerich\CardDavClient\AddressbookCollection;
use MStilkerich\CardDavClient\Config;
use Phore\ObjectStore\ObjectStore;
use Sabre\VObject\Component\VCard;

/**
 * CardDAV is the authoritative contact repository. One identity map and
 * change set per incoming mail; SQLite is used only for technical history.
 */
final class CardDavContactStore
{
    private ?AddressbookCollection $book = null;
    private ?AutomationStorage $history = null;
    private VCardMapper $mapper;
    /** @var array<string,array{contact:Contact,card:VCard,uri:?string,etag:?string,before:?array}> */
    private array $loaded = [];
    private bool $active = false;

    /**
     * @param string $url Exact address book collection URL (HTTPS).
     * @param ObjectStore|\Closure():ObjectStore $storage Private document store, initialized lazily if a closure.
     * @param class-string<ContactData> $dataClass Application DTO with initialized public fields.
     * @example new CardDavContactStore($url, $user, $password, $store, ApplicantData::class)
     * @see ContactData
     */
    public function __construct(
        private readonly string $url,
        private readonly string $username,
        #[\SensitiveParameter] private readonly string $password,
        private readonly ObjectStore|\Closure $storage,
        private readonly string $dataClass = ContactData::class,
    ) {
        $parts = parse_url($url);
        if (($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || $username === '' || $password === '') {
            throw new \InvalidArgumentException('Configure an HTTPS CardDAV collection URL and credentials.');
        }
        if (!is_a($dataClass, ContactData::class, true)) {
            throw new \InvalidArgumentException('Contact DTO must extend ContactData.');
        }
        $this->mapper = new VCardMapper();
    }

    /** @internal Technical history remains available to Contact::mailHistory(). */
    public function bind(AutomationStorage $history): void
    {
        $this->history = $history;
    }

    /** @internal Start one message unit of work. */
    public function begin(): void
    {
        if ($this->active) {
            throw new \LogicException('Contact unit of work already active.');
        }
        $this->active = true;
    }

    /** @internal Discard in-memory changes and invalidate scoped storage handles. */
    public function end(): void
    {
        foreach ($this->loaded as $entry) {
            $entry['contact']->getStorage()->close();
        }
        $this->loaded = [];
        $this->active = false;
    }

    /** Find exactly one contact by a known address; duplicates are errors. @see self::findById() */
    public function findByEmail(string $email): ?Contact
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid contact lookup email.');
        }
        $matches = [];
        foreach ($this->book()->query(['EMAIL' => '/' . $email . '/=']) as $uri => $row) {
            $contact = $this->remember($uri, $row['vcard'], $row['etag']);
            if (in_array($email, $contact->getData()->emailAddresses, true)) {
                $matches[$contact->id] = $contact;
            }
        }
        foreach ($this->loaded as $entry) {
            $contact = $entry['contact'];
            if (in_array($email, $contact->getData()->emailAddresses, true)) {
                $matches[$contact->id] = $contact;
            }
        }
        if (count($matches) > 1) {
            throw new \RuntimeException('Ambiguous CardDAV email: multiple contact UIDs match.');
        }
        return $matches === [] ? null : reset($matches);
    }

    public function findById(string $id): ?Contact
    {
        if (isset($this->loaded[$id])) {
            return $this->loaded[$id]['contact'];
        }
        $matches = [];
        foreach ($this->book()->query(['UID' => '/' . $id . '/=']) as $uri => $row) {
            if ((string)$row['vcard']->UID === $id) {
                $matches[] = $this->remember($uri, $row['vcard'], $row['etag']);
            }
        }
        return $matches[0] ?? null;
    }

    /** @return iterable<Contact> Query the address book, then include staged new contacts. */
    public function all(): iterable
    {
        foreach ($this->book()->query([]) as $uri => $row) {
            $this->remember($uri, $row['vcard'], $row['etag']);
        }
        foreach ($this->loaded as $entry) {
            yield $entry['contact'];
        }
    }

    /** Stage a contact; use an existing matching contact rather than creating a duplicate. */
    public function create(string $email, ?string $name = null): Contact
    {
        $email = strtolower(trim($email));
        $existing = $this->findByEmail($email);
        if ($existing !== null) {
            return $existing;
        }
        $uid = 'urn:uuid:' . \Sabre\VObject\UUIDUtil::getUUID();
        $data = new ($this->dataClass)($uid);
        $data->name = $name ?? '';
        $data->emailAddresses = [$email];
        $card = new VCard(['VERSION' => '4.0', 'UID' => $uid, 'FN' => $name ?: $email]);
        $contact = $this->makeContact($data);
        $this->loaded[$uid] = [
            'contact' => $contact, 'card' => $card, 'uri' => null, 'etag' => null, 'before' => null,
        ];
        return $contact;
    }

    /**
     * Commit staged DTO and storage changes. No unconditional update on ETag
     * conflicts. CardDAV and the object store have no common transaction.
     *
     * @internal
     */
    public function commit(): void
    {
        foreach ($this->loaded as $entry) {
            $data = $entry['contact']->getData();
            $this->mapper->validate($data);
            if ($entry['before'] !== get_object_vars($data)) {
                foreach ($data->emailAddresses as $email) {
                    $this->findByEmail($email);
                }
            }
        }
        foreach ($this->loaded as $id => &$entry) {
            $data = $entry['contact']->getData();
            if ($entry['before'] !== get_object_vars($data)) {
                $this->mapper->write($entry['card'], $data, $entry['before']);
                if ($entry['uri'] === null) {
                    $result = $this->book()->createCard($entry['card']);
                    $entry['uri'] = $result['uri'];
                    $entry['etag'] = $result['etag'];
                } else {
                    if ($entry['etag'] === '') {
                        throw new \RuntimeException('Missing CardDAV ETag for contact ' . $id);
                    }
                    $etag = $this->book()->updateCard($entry['uri'], $entry['card'], $entry['etag']);
                    if ($etag === null) {
                        throw new \RuntimeException('Concurrent CardDAV update for contact ' . $id);
                    }
                    $entry['etag'] = $etag;
                }
                $entry['before'] = get_object_vars($data);
            }
            $entry['contact']->getStorage()->commit();
        }
        unset($entry);
    }

    /** @internal Preview only field names, status transitions and object counts. */
    public function changes(): array
    {
        $changes = [];
        foreach ($this->loaded as $entry) {
            $contact = $entry['contact'];
            $data = get_object_vars($contact->getData());
            $before = $entry['before'];
            $fields = [];
            foreach ($data as $field => $value) {
                if ($field !== 'uid' && ($before === null || $value !== $before[$field])) {
                    $fields[] = $field;
                }
            }
            $count = $contact->getStorage()->changeCount();
            if ($fields !== [] || $count !== 0) {
                $changes[] = ['uid' => $contact->id, 'new' => $before === null,
                    'fields' => $fields, 'statusBefore' => $before['status'] ?? null,
                    'statusAfter' => $data['status'], 'objectChanges' => $count];
            }
        }
        return $changes;
    }

    private function book(): AddressbookCollection
    {
        if (!$this->active) {
            throw new \LogicException('Contact access requires an active unit of work.');
        }
        if ($this->book === null) {
            Config::init(); // Do not log card contents or authentication headers.
            $url = rtrim($this->url, '/') . '/';
            $this->book = new AddressbookCollection($url, new Account($url, [
                'username' => $this->username,
                'password' => $this->password,
            ]));
        }
        return $this->book;
    }

    private function remember(string $uri, VCard $card, string $etag): Contact
    {
        $uid = (string)$card->UID;
        if (isset($this->loaded[$uid])) {
            if ($this->loaded[$uid]['uri'] !== $uri) {
                throw new \RuntimeException('Duplicate CardDAV UID: ' . $uid);
            }
            return $this->loaded[$uid]['contact'];
        }
        $data = $this->mapper->read($card, $this->dataClass);
        $contact = $this->makeContact($data);
        $this->loaded[$uid] = [
            'contact' => $contact, 'card' => $card, 'uri' => $uri, 'etag' => $etag,
            'before' => get_object_vars($data),
        ];
        return $contact;
    }

    private function makeContact(ContactData $data): Contact
    {
        return new Contact(
            $data->uid,
            $this->history ?? throw new \LogicException('CardDAV contact history is not bound.'),
            $data->name,
            $data->emailAddresses[0] ?? '',
            array_map(static fn (string $email): ContactAlias => new ContactAlias($email, null, 'carddav'),
                $data->emailAddresses),
            $data,
            new ContactStorage($this->storage, $data->uid),
        );
    }
}
