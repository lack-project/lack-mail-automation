<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

use Phore\MailClient\Email;

/** Application-owned delivery transport for an explicitly scheduled send. */
interface DraftSender
{
    /**
     * Deliver a prepared message through the configured transport.
     *
     * Throw on failed or uncertain delivery so the engine retains its guard.
     *
     * @example $sender->send($draft);
     * @see MailActions
     */
    public function send(Email $draft): void;
}
