<?php
declare(strict_types=1);
namespace Lack\MailAutomation;

use Phore\MailClient\Email;
use Phore\MailClient\MailClient;

enum ThreadContactPolicy: string
{
    case Disabled = 'disabled';
    case Review = 'review';
    case Auto = 'auto';
}

final class ReplyContactResolver implements ContactResolver
{
    private ?MailClient $client = null;
    private ?AutomationStorage $storage = null;

    public function __construct(private readonly ThreadContactPolicy $policy = ThreadContactPolicy::Review)
    {
    }

    public function bind(MailClient $client, AutomationStorage $storage): void
    {
        if ($this->client !== null || $this->storage !== null) { throw new \LogicException('Contact resolver is already bound.'); }
        $this->client = $client;
        $this->storage = $storage;
    }

    public function resolve(Email $mail): ContactResolution
    {
        $client = $this->client ?? throw new \LogicException('Contact resolver is not bound.');
        $storage = $this->storage ?? throw new \LogicException('Contact resolver is not bound.');
        $from = count($mail->from()) === 1 ? $mail->from()[0]->getAddress() : null;
        $known = $from === null ? null : $storage->contacts()->findByEmail($from);

        if ($from === null || ($client->fromAddress() !== null && $from === $client->fromAddress()->getAddress())) {
            return new ContactResolution($known === null ? ContactResolutionStatus::Unknown : ContactResolutionStatus::KnownAddress, $known);
        }

        $references = array_values(array_unique(array_filter([$mail->inReplyTo(), ...array_reverse($mail->references())])));
        if ($this->policy === ThreadContactPolicy::Disabled || $references === []) {
            return new ContactResolution($known === null ? ContactResolutionStatus::Unknown : ContactResolutionStatus::KnownAddress, $known);
        }

        $evidence = null;
        foreach ($references as $reference) {
            $candidate = $storage->sentEvidence($reference);
            if ($candidate !== null) {
                $evidence = $candidate;
                break;
            }
        }
        if ($evidence === null) {
            return new ContactResolution($known === null ? ContactResolutionStatus::OutgoingMissing : ContactResolutionStatus::KnownAddress, $known);
        }

        try {
            $client->peek($evidence->serverId);
        } catch (\RuntimeException $error) {
            if (str_contains(strtolower($error->getMessage()), 'no longer exists')) {
                return new ContactResolution(ContactResolutionStatus::OutgoingMissing, $known);
            }
            throw $error;
        }

        $recipientContact = $storage->contacts()->findByEmail($evidence->recipientEmail);
        if ($known !== null && $recipientContact !== null && $known->id !== $recipientContact->id) {
            return new ContactResolution(ContactResolutionStatus::Conflict, $known, false, null);
        }
        if ($known !== null && $recipientContact === null && $known->primaryEmail !== strtolower($evidence->recipientEmail)) {
            return new ContactResolution(ContactResolutionStatus::Conflict, $known, false, null);
        }
        if ($known !== null) {
            return new ContactResolution(ContactResolutionStatus::KnownAddress, $known, false, $evidence);
        }

        // Thread headers are not identity proof. Only opt-in Auto may add an alias.
        if ($this->policy === ThreadContactPolicy::Review) {
            return new ContactResolution(ContactResolutionStatus::AliasReview, null, false, $evidence);
        }
        if ($recipientContact !== null) {
            $recipientContact->addAlias($from, source: 'verified_reply');
            return new ContactResolution(ContactResolutionStatus::AliasAdded, $recipientContact, true, $evidence);
        }

        $created = $storage->contacts()->create($evidence->recipientEmail, source: 'verified_reply');
        $aliasAdded = strtolower($from) !== strtolower($evidence->recipientEmail);
        if ($aliasAdded) { $created->addAlias($from, source: 'verified_reply'); }
        return new ContactResolution(ContactResolutionStatus::ContactCreated, $created, $aliasAdded, $evidence);
    }

    public function learnAliasFromReply(Email $mail): ContactResolution
    { return $this->resolve($mail); }
}
