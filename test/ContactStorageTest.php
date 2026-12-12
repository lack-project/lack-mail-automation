<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Test;

use PHPUnit\Framework\TestCase;

final class ContactStorageTest extends TestCase
{
    public function testContactObjectStorageStagesChangesAndIsolatesUids(): void
    {
        $root = sys_get_temp_dir() . '/lack-object-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        try {
            $backend = new \Phore\ObjectStore\ObjectStore(
                new \Phore\ObjectStore\Driver\FileSystemObjectStoreDriver($root),
            );
            $one = new \Lack\MailAutomation\Contact\ContactStorage($backend, 'uid-one');
            $two = new \Lack\MailAutomation\Contact\ContactStorage($backend, 'uid-two');
            $one->write('documents/cv.pdf', 'preview');
            self::assertSame(['documents/cv.pdf'], $one->files());
            self::assertFalse($two->exists('documents/cv.pdf'));
            $one->close();

            $one = new \Lack\MailAutomation\Contact\ContactStorage($backend, 'uid-one');
            self::assertFalse($one->exists('documents/cv.pdf'));
            $one->write('documents/cv.pdf', 'committed');
            $one->commit();
            self::assertSame('committed', $one->read('documents/cv.pdf'));
            self::assertSame(['documents/cv.pdf'], $one->files());
            self::assertSame([], $two->files());
            $one->delete('documents/cv.pdf');
            $one->close();

            $one = new \Lack\MailAutomation\Contact\ContactStorage($backend, 'uid-one');
            self::assertSame('committed', $one->read('documents/cv.pdf'));
            $this->expectException(\InvalidArgumentException::class);
            $one->read('../other/cv.pdf');
        } finally {
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testCardDavDtoAndCategoriesPreserveUnknownProperties(): void
    {
        $card = new \Sabre\VObject\Component\VCard([
            'VERSION' => '4.0',
            'UID' => 'urn:uuid:contact-test',
            'FN' => 'Anna',
            'EMAIL' => 'anna@example.org',
            'X-OTHER-CLIENT' => 'preserve',
            'CATEGORIES' => ['Customers', 'lack:automation', 'lack:status:lead'],
        ]);
        $mapper = new \Lack\MailAutomation\Contact\VCardMapper();
        $data = $mapper->read($card, \Lack\MailAutomation\Contact\ContactData::class);
        self::assertTrue($data->automationEnabled);
        self::assertSame('lead', $data->status);
        self::assertSame(['Customers'], $data->categories);
        $before = get_object_vars($data);
        $data->status = 'verified';
        $data->postalCode = '12345';
        $data->emailAddresses[] = 'new@example.org';
        $mapper->write($card, $data, $before);
        $reloaded = $mapper->read($card, \Lack\MailAutomation\Contact\ContactData::class);
        self::assertSame('verified', $reloaded->status);
        self::assertSame('12345', $reloaded->postalCode);
        self::assertSame(['anna@example.org', 'new@example.org'], $reloaded->emailAddresses);
        self::assertSame('preserve', (string)$card->{'X-OTHER-CLIENT'});
    }
}
