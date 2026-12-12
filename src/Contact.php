<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

use Lack\MailAutomation\Contact\ContactData;
use Lack\MailAutomation\Contact\ContactStorage;

/** One CardDAV identity with its current DTO and staged document storage. */
final class Contact
{
    public readonly string $id;

    /**
     * Bind data and documents to the immutable address book UID.
     *
     * @example $contact = new Contact($data, new ContactStorage($store, $data->uid));
     * @see ContactData
     */
    public function __construct(
        private readonly ContactData $data,
        private readonly ContactStorage $storage,
    ) {
        $this->id = $data->uid;
    }

    /**
     * Return the current typed address book data.
     *
     * Changes are staged until the action succeeds. Do not retain the object
     * beyond the current mail; the next run reads the address book again.
     *
     * @example $contact->getData()->automationEnabled = true;
     * @see self::getStorage()
     */
    public function getData(): ContactData
    {
        return $this->data;
    }

    /**
     * Return document storage scoped to the immutable contact UID.
     *
     * Writes and deletions are staged with the contact changes.
     *
     * @example $contact->getStorage()->write('cv.pdf', $bytes);
     * @see ContactStorage
     */
    public function getStorage(): ContactStorage
    {
        return $this->storage;
    }
}
