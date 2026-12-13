<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

use Lack\MailAutomation\Contact\CardDavContactStore;
use Phore\Log\PhoreLogger;
use Phore\MailClient\MailboxConfig;

/** Configuration for the standard contact-based mail automation bootstrap. */
final readonly class MailAutomationConfig
{
    /**
     * Configure mailbox, contacts and action discovery in one place.
     *
     * The address book owns the ObjectStore connection. Mail bodies and history
     * are read through scoped tools as needed; no database or saved cursor is required.
     *
     * @param MailboxConfig|string $mailbox Config object or readable YAML/JSON file.
     * @param string $actionsDirectory Directory containing attributed action classes.
     * @param CardDavContactStore $cardDav Address book and private ObjectStore.
     * @param array<string,mixed> $aiOptions Options passed to the AI harness.
     * @param string $actionPattern Filename pattern for action discovery.
     * @param bool $flagUnhandled Flag unmatched mail for manual review.
     * @param string $lockFile Shared process lock for all workers of this mailbox.
     * @param PhoreLogger|null $logger Application logger.
     * @param list<string> $historyFolders Additional IMAP archives exposed to the contact mailbox policy.
     * @throws \InvalidArgumentException When a required path or pattern is empty.
     * @example $config = new MailAutomationConfig($mailbox, __DIR__ . '/actions', $cardDav);
     * @see MailAutomation::fromConfig()
     */
    public function __construct(
        public MailboxConfig|string $mailbox,
        public string $actionsDirectory,
        public CardDavContactStore $cardDav,
        public array $aiOptions = [],
        public string $actionPattern = '*Action.php',
        public bool $flagUnhandled = true,
        public string $lockFile = 'var/mail-automation.lock',
        public ?PhoreLogger $logger = null,
        public array $historyFolders = [],
    ) {
        foreach (['actionsDirectory' => $actionsDirectory, 'actionPattern' => $actionPattern,
            'lockFile' => $lockFile] as $name => $value) {
            if (trim($value) === '') {
                throw new \InvalidArgumentException('Mail automation ' . $name . ' must not be empty.');
            }
        }
        foreach ($historyFolders as $folder) {
            if (!is_string($folder) || trim($folder) === '') {
                throw new \InvalidArgumentException('Mail history folders must be nonempty IMAP folder names.');
            }
        }
    }
}
