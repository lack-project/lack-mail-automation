<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

use Lack\MailAutomation\Content\AiMail;
use Phore\Log\PhoreLogger;
use Phore\MailClient\Email;
use Phore\MailClient\MailClient;

/** Current source mail and the resources available to its action. */
final class MailContext
{
    /** Semantic routing result, also available in a preview. */
    public ?string $selectedAction = null;
    public bool $routingEvaluated = false;

    /**
     * @param list<string> $historyFolders IMAP folders read for contact correspondence.
     * @example $context = new MailContext($mail, 'INBOX', 'incoming', $contact, $logger, false, $client);
     * @see \Lack\MailAutomation\Attributes\OnMailAction
     */
    public function __construct(
        public readonly Email $mail,
        public readonly string $folder,
        public readonly string $direction,
        public ?Contact $contact,
        public PhoreLogger $logger,
        public readonly bool $dryRun,
        public readonly MailClient $client,
        public readonly ?Contacts $contacts = null,
        public ?AiMail $mailContent = null,
        public bool $contactAmbiguous = false,
        public array $historyFolders = [],
    ) {
    }

    /**
     * Read a flag from the current source message.
     *
     * @example if ($context->hasFlag('review')) { return MailActions::actionRequired(); }
     * @see MailActions
     */
    public function hasFlag(string $flag): bool
    {
        return in_array($flag, $this->mail->flags(), true);
    }

    /**
     * Find or stage a contact and associate it with the current action.
     *
     * The application must validate a lead address before calling this method.
     * The contact is persisted only after successful action processing.
     *
     * @throws \LogicException If no CardDAV contact store is configured.
     * @example $contact = $context->createContact('lead@example.org', 'Anna');
     * @see Contact::getData()
     */
    public function createContact(string $email, ?string $name = null): Contact
    {
        $contacts = $this->contacts
            ?? throw new \LogicException('Cannot create a contact: MailContext has no CardDAV contact store.');
        $this->contact = $contacts->create($email, $name);
        $this->contactAmbiguous = false;
        return $this->contact;
    }
}
