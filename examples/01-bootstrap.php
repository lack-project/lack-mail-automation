<?php

declare(strict_types=1);

use Lack\MailAutomation\Contact\CardDavContactStore;
use Lack\MailAutomation\MailAutomation;
use Lack\MailAutomation\MailAutomationConfig;
use Phore\ObjectStore\Driver\FileSystemObjectStoreDriver;
use Phore\ObjectStore\ObjectStore;

// Create examples/var/contacts once with mode 0700 before starting the CLI.
return MailAutomation::fromConfig(new MailAutomationConfig(
    mailbox: __DIR__ . '/mailbox.yml',
    actionsDirectory: __DIR__ . '/actions',
    lockFile: __DIR__ . '/var/mail-automation.lock',
    cardDav: new CardDavContactStore(
        url: 'https://recruiting@dav.example.org/recruiting/contacts/',
        passwordFile: '/run/secrets/carddav_password',
        storage: new ObjectStore(new FileSystemObjectStoreDriver(__DIR__ . '/var/contacts')),
    ),
));
