<?php

declare(strict_types=1);

use Lack\MailAutomation\Contact\CardDavContactStore;
use Lack\MailAutomation\MailAutomation;
use Lack\MailAutomation\MailAutomationConfig;
use Phore\ObjectStore\Driver\FileSystemObjectStoreDriver;
use Phore\ObjectStore\ObjectStore;

$root = __DIR__ . '/var/contacts';

return MailAutomation::fromConfig(new MailAutomationConfig(
    mailbox: __DIR__ . '/mailbox.yaml',
    actionsDirectory: __DIR__ . '/actions',
    cardDav: new CardDavContactStore(
        url: getenv('CARDDAV_URL') ?: 'https://dav.example.org/recruiting/contacts/',
        username: getenv('CARDDAV_USER') ?: 'recruiting',
        password: trim(file_get_contents('/run/secrets/carddav_password')),
        storage: static function () use ($root): ObjectStore {
            if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
                throw new RuntimeException('Cannot create private contact storage: ' . $root);
            }
            return new ObjectStore(new FileSystemObjectStoreDriver($root));
        },
    ),
));
