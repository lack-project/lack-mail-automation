<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

use Lack\MailAutomation\Contact\CardDavContactStore;

/** Contact lookup and creation within the current mail's unit of work. */
final class Contacts implements \IteratorAggregate
{
    /**
     * @example $contacts = new Contacts($cardDavStore);
     * @see CardDavContactStore
     */
    public function __construct(private readonly CardDavContactStore $store)
    {
    }

    /**
     * Find one contact by an address listed in the address book.
     *
     * @throws \RuntimeException If several contact UIDs have the same address.
     * @example $contact = $contacts->findByEmail('anna@example.org');
     * @see self::findById()
     */
    public function findByEmail(string $email): ?Contact
    {
        return $this->store->findByEmail($email);
    }

    /**
     * Find the contact with an immutable CardDAV UID, or null when absent.
     *
     * @example $contact = $contacts->findById($uid);
     * @see self::findByEmail()
     */
    public function findById(string $id): ?Contact
    {
        return $this->store->findById($id);
    }

    /**
     * Stage a new contact or return the existing contact with this address.
     *
     * @example $contact = $contacts->create('anna@example.org', 'Anna');
     * @see MailContext::createContact()
     */
    public function create(string $email, ?string $name = null): Contact
    {
        return $this->store->create($email, $name);
    }

    /**
     * List address book contacts, including contacts staged in this mail.
     *
     * @return iterable<Contact>
     * @example foreach ($contacts->all() as $contact) { $data = $contact->getData(); }
     * @see self::getIterator()
     */
    public function all(): iterable
    {
        return $this->store->all();
    }

    /**
     * @return \Traversable<Contact>
     * @example foreach ($contacts as $contact) { $data = $contact->getData(); }
     * @see self::all()
     */
    public function getIterator(): \Traversable
    {
        yield from $this->all();
    }
}
