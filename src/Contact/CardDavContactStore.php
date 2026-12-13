<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Contact;

use Lack\MailAutomation\Contact;
use MStilkerich\CardDavClient\Account;
use MStilkerich\CardDavClient\AddressbookCollection;
use MStilkerich\CardDavClient\Config;
use Phore\ObjectStore\ObjectStore;
use Sabre\VObject\Component\VCard;

/**
 * CardDAV is the authoritative contact repository. One identity map and
 * change set per incoming mail. The object store holds contact documents.
 */
final class CardDavContactStore
{
    private ?AddressbookCollection $book = null;
    private ?ObjectStore $backend = null;
    private readonly string $url;
    private readonly string $username;
    private VCardMapper $mapper;
    /** @var array<string,array{contact:Contact,card:VCard,uri:?string,etag:?string,before:?array}> */
    private array $loaded = [];
    private bool $active = false;

    /**
     * Configure one address book and its private object store without connecting.
     *
     * The URL contains the username, percent-encoded when necessary. Passwords
     * belong in a separate local file, read during check() or the first lookup.
     * Only trailing CR/LF characters are removed from the file contents.
     *
     * @param string $url HTTPS collection URL, e.g. https://anna%40example.org@dav.example.org/contacts/.
     * @param string $passwordFile Readable local file containing the CardDAV password.
     * @param ObjectStore|\Closure():ObjectStore $storage Private store, initialized lazily if a closure.
     * @param class-string<ContactData> $dataClass Application DTO with initialized public fields.
     * @throws \InvalidArgumentException For an invalid URL, empty file path or incompatible DTO.
     * @example new CardDavContactStore($url, '/run/secrets/carddav-password', $store, ApplicantData::class)
     * @see self::check()
     */
    public function __construct(
        #[\SensitiveParameter] string $url,
        private readonly string $passwordFile,
        private readonly ObjectStore|\Closure $storage,
        private readonly string $dataClass = ContactData::class,
    ) {
        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || !isset($parts['user']) || $parts['user'] === ''
            || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException(
                'Configure an HTTPS CardDAV collection URL with a username and without a password, query or fragment.',
            );
        }
        $username = rawurldecode($parts['user']);
        if (preg_match('/[\x00-\x1f\x7f]/', $username)) {
            throw new \InvalidArgumentException('CardDAV URL username contains control characters.');
        }
        if ($passwordFile === '') {
            throw new \InvalidArgumentException('Configure a non-empty CardDAV password file path.');
        }
        if (!is_a($dataClass, ContactData::class, true)) {
            throw new \InvalidArgumentException('Contact DTO must extend ContactData: ' . $dataClass);
        }

        // Zugangsdaten getrennt halten: Requests und Fehlermeldungen nutzen die bereinigte URL.
        $this->username = $username;
        $this->url = 'https://' . $parts['host']
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '/');
        $this->mapper = new VCardMapper();
    }

    /**
     * Verify the configured address book, DTO and private object storage.
     *
     * PROPFIND checks the authenticated user's read, update and create rights;
     * REPORT verifies contact lookup. Unsupported privilege reporting fails
     * closed. No contact is created or changed. A random technical object is
     * written, read and removed outside contacts/; listing stops at one object.
     *
     * @throws \RuntimeException For unavailable or insufficient access.
     * @throws \InvalidArgumentException For an unsupported application DTO.
     * @example $contacts->check();
     * @see \Lack\MailAutomation\MailAutomation::check()
     */
    public function check(): void
    {
        if ($this->active) {
            throw new \LogicException('Cannot check CardDAV during contact processing.');
        }

        // DTO-Fehler erkennen, bevor Verbindungen oder Schreibproben beginnen.
        $data = new ($this->dataClass)('urn:uuid:00000000-0000-4000-8000-000000000000');
        $data->emailAddresses = ['probe@example.invalid'];
        $this->mapper->validate($data);
        $url = rtrim($this->url, '/') . '/';

        // Der Client verwirft unbekannte DAV-Properties; ACLs daher direkt lesen.
        $curl = curl_init($url);
        if ($curl === false) {
            throw new \RuntimeException('CardDAV preflight could not initialize cURL: ' . $url);
        }
        $xml = '';
        $tooLarge = false;
        $configured = curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => 'PROPFIND',
            CURLOPT_POSTFIELDS => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/>'
                . '<d:current-user-privilege-set/></d:prop></d:propfind>',
            CURLOPT_HTTPHEADER => ['Depth: 0', 'Content-Type: application/xml; charset=UTF-8'],
            CURLOPT_USERNAME => $this->username,
            CURLOPT_PASSWORD => $this->readPassword(),
            CURLOPT_HTTPAUTH => CURLAUTH_ANY,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$xml): int {
                if (str_starts_with($header, 'HTTP/')) {
                    $xml = '';
                }
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$xml, &$tooLarge): int {
                if (strlen($xml) + strlen($chunk) > 1_048_576) {
                    $tooLarge = true;
                    return 0;
                }
                $xml .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!$configured) {
            throw new \RuntimeException('CardDAV preflight could not configure cURL: ' . $url);
        }
        if (curl_exec($curl) === false) {
            $reason = $tooLarge ? 'property response exceeds 1 MiB'
                : curl_strerror(curl_errno($curl));
            throw new \RuntimeException('CardDAV PROPFIND failed for ' . $url . ': ' . $reason);
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status !== 207) {
            throw new \RuntimeException(
                'CardDAV PROPFIND failed for ' . $url . ': HTTP ' . $status
                . ' (expected 207; configure the final collection URL without redirects).',
            );
        }

        // Nur erfolgreiche Properties genau dieser Collection auswerten.
        $document = new \DOMDocument();
        $previousErrors = libxml_use_internal_errors(true);
        try {
            if (stripos($xml, '<!DOCTYPE') !== false
                || !$document->loadXML($xml, LIBXML_NONET)
                || $document->doctype !== null) {
                throw new \RuntimeException('CardDAV PROPFIND returned invalid XML for ' . $url);
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrors);
        }
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:carddav');
        $expected = parse_url($url);
        $addressbook = false;
        $privileges = [];
        foreach ($xpath->query('/d:multistatus/d:response') as $response) {
            $href = parse_url(trim($xpath->evaluate('string(d:href)', $response)));
            if ($href === false || !str_starts_with($href['path'] ?? '', '/')
                || (isset($href['scheme']) && !isset($href['host']))
                || isset($href['user']) || isset($href['pass']) || isset($href['query']) || isset($href['fragment'])
                || strtolower($href['scheme'] ?? 'https') !== 'https'
                || strtolower($href['host'] ?? $expected['host']) !== strtolower($expected['host'])
                || (isset($href['host']) ? ($href['port'] ?? 443) : ($expected['port'] ?? 443))
                    !== ($expected['port'] ?? 443)
                || rtrim($href['path'], '/') !== rtrim($expected['path'] ?? '/', '/')) {
                continue;
            }
            foreach ($xpath->query('d:propstat', $response) as $propstat) {
                $propStatus = trim($xpath->evaluate('string(d:status)', $propstat));
                if (!preg_match('~^HTTP/\d+(?:\.\d+)? +200(?: |$)~', $propStatus)) {
                    continue;
                }
                $addressbook = $addressbook
                    || $xpath->evaluate('boolean(d:prop/d:resourcetype/c:addressbook)', $propstat);
                foreach ($xpath->query('d:prop/d:current-user-privilege-set/d:privilege/*', $propstat) as $privilege) {
                    if ($privilege->namespaceURI === 'DAV:') {
                        $privileges[$privilege->localName] = true;
                    }
                }
            }
        }
        if (!$addressbook) {
            throw new \RuntimeException('CardDAV preflight requires an address book collection: ' . $url);
        }
        if (!isset($privileges['all'])
            && (!isset($privileges['read'])
                || (!isset($privileges['write'])
                    && (!isset($privileges['write-content']) || !isset($privileges['bind']))))) {
            throw new \RuntimeException(
                'CardDAV preflight cannot verify read, write-content and bind privileges for '
                . $url . '; access is denied or DAV:current-user-privilege-set is unavailable.',
            );
        }
        $this->book(requireActiveUnit: false)->query([], ['UID', 'FN'], limit: 1);

        // Schreib-/Lesetest bleibt außerhalb sämtlicher Kontaktverzeichnisse.
        $backend = $this->objectStore();
        $key = 'mail-automation-check/' . bin2hex(random_bytes(16));
        $object = $backend->object($key);
        if ($object->exists()) {
            throw new \RuntimeException('ObjectStore preflight probe already exists: ' . $key);
        }
        try {
            $bytes = random_bytes(32);
            $object->put($bytes);
            if ($object->get() !== $bytes) {
                throw new \RuntimeException('ObjectStore preflight read differs from write: ' . $key);
            }
            $listed = false;
            $backend->walk(static function (\Phore\ObjectStore\Type\ObjectStoreObject $entry) use (&$listed): bool {
                $listed = true;
                return false;
            });
            if (!$listed) {
                throw new \RuntimeException('ObjectStore preflight returned an empty listing after write: ' . $key);
            }
        } finally {
            if ($object->exists()) {
                $object->remove();
            }
        }
        if ($object->exists()) {
            throw new \RuntimeException('ObjectStore preflight could not remove its probe: ' . $key);
        }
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

    private function book(bool $requireActiveUnit = true): AddressbookCollection
    {
        if ($requireActiveUnit && !$this->active) {
            throw new \LogicException('Contact access requires an active unit of work.');
        }
        if ($this->book === null) {
            Config::init(); // Do not log card contents or authentication headers.
            $url = rtrim($this->url, '/') . '/';
            $this->book = new AddressbookCollection($url, new Account($url, [
                'username' => $this->username,
                'password' => $this->readPassword(),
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

    /**
     * Return the configured store shared by contact documents and the delivery journal.
     *
     * @internal The engine initializes the store lazily; contact actions use getStorage().
     * @example $store = $contacts->objectStore();
     * @see Contact::getStorage()
     */
    public function objectStore(): ObjectStore
    {
        return $this->backend ??= ($this->storage instanceof \Closure ? ($this->storage)() : $this->storage);
    }

    private function readPassword(): string
    {
        if (!is_file($this->passwordFile) || !is_readable($this->passwordFile)) {
            throw new \RuntimeException('Cannot read CardDAV password file: ' . $this->passwordFile);
        }
        $contents = @file_get_contents($this->passwordFile);
        if ($contents === false) {
            throw new \RuntimeException('Reading CardDAV password file failed: ' . $this->passwordFile);
        }
        $password = rtrim($contents, "\r\n");
        if ($password === '') {
            throw new \RuntimeException('CardDAV password file is empty: ' . $this->passwordFile);
        }
        return $password;
    }

    private function makeContact(ContactData $data): Contact
    {
        return new Contact(
            $data,
            new ContactStorage(fn (): ObjectStore => $this->objectStore(), $data->uid),
        );
    }
}
