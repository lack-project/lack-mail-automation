<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Runtime;

use Phore\MailClient\Email;
use Phore\ObjectStore\ObjectStore;

/**
 * @internal A pending delivery marker, never mail content or conversation state.
 *
 * The engine holds its process lock while checking and writing this marker.
 * A leftover marker requires manual reconciliation; it is never auto-replayed.
 */
final readonly class DeliveryJournal
{
    public function __construct(private ObjectStore $store, private string $accountId)
    {
    }

    public function check(): void
    {
        $key = 'automation/check-' . bin2hex(random_bytes(16));
        $object = $this->store->object($key);
        $probe = bin2hex(random_bytes(16));
        try {
            $object->put($probe);
            if ($object->get() !== $probe) {
                throw new \RuntimeException('ObjectStore preflight read differs from write: ' . $key);
            }
        } finally {
            if ($object->exists()) {
                $object->remove();
            }
        }
        if ($object->exists()) {
            throw new \RuntimeException('ObjectStore preflight could not remove probe: ' . $key);
        }
    }

    public function assertAvailable(Email $mail): void
    {
        $key = $this->key($mail);
        if ($this->store->object($key)->exists()) {
            throw new \RuntimeException(
                'Unresolved mail delivery for ' . ($mail->messageId() ?? $mail->id())
                . '. Reconcile Drafts/Sent and contact changes, then remove ObjectStore marker: ' . $key,
            );
        }
    }

    public function reserve(Email $mail): void
    {
        $this->assertAvailable($mail);
        $this->store->object($this->key($mail))->put(json_encode([
            'state' => 'pending',
            'sourceId' => $mail->id(),
            'startedAt' => gmdate(DATE_ATOM),
        ], JSON_THROW_ON_ERROR));
    }

    public function release(Email $mail): void
    {
        $this->store->object($this->key($mail))->remove();
    }

    private function key(Email $mail): string
    {
        $identity = $mail->messageId() ?? $mail->id()
            ?? throw new \LogicException('Delivery requires an IMAP message identity.');
        return 'automation/' . hash('sha256', $this->accountId)
            . '/delivery/' . hash('sha256', $identity) . '.json';
    }
}
