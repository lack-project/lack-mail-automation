<?php
declare(strict_types=1);
namespace Lack\MailAutomation\Test;

use DateTimeImmutable;
use Lack\MailAutomation\HistoryFilter;
use Lack\MailAutomation\HistoryFilterResult;
use Lack\MailAutomation\MailActions;
use Lack\MailAutomation\MailAutomation;
use Lack\MailAutomation\SqliteStorage;
use PDO;
use Phore\MailClient\Body;
use Phore\MailClient\Email;
use PHPUnit\Framework\TestCase;

final class SqliteStorageTest extends TestCase
{
    public function testPreflightPreservesStoredDataAndAnOuterTransaction(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $storage = new SqliteStorage($pdo);
        $storage->bindAccount('preflight-test');
        $before = $pdo->query('SELECT * FROM automation_state ORDER BY k')->fetchAll(PDO::FETCH_ASSOC);

        $pdo->beginTransaction();
        $storage->metadataSet('test', 'outer', 'kept', 'value');
        $storage->check();

        self::assertTrue($pdo->inTransaction());
        self::assertSame('value', $storage->metadataGet('test', 'outer', 'kept'));
        self::assertSame($before, $pdo->query('SELECT * FROM automation_state ORDER BY k')->fetchAll(PDO::FETCH_ASSOC));
        $pdo->rollBack();
        self::assertNull($storage->metadataGet('test', 'outer', 'kept'));
    }

    public function testPreflightRejectsReadOnlyStorageWithoutLeavingProbeState(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $storage = new SqliteStorage($pdo);
        $pdo->exec('PRAGMA query_only = ON');
        try {
            $storage->check();
            self::fail('Read-only storage must fail before mail processing.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('SQLite preflight failed for :memory:', $error->getMessage());
            self::assertInstanceOf(\PDOException::class, $error->getPrevious());
        }
        self::assertSame(0, (int)$pdo->query('SELECT COUNT(*) FROM automation_state')->fetchColumn());
        self::assertFalse($pdo->inTransaction());
    }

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

    public function testContactAliasesMetadataAndTagsPersistImmediately(): void
    {
        $storage = new SqliteStorage(new PDO('sqlite::memory:'));
        $storage->bindAccount('account-1');

        $contact = $storage->contacts()->create('anna@old.example', 'Anna', 'verified_reply');
        $contact->metadata->set('classification', 'b2b');
        $contact->setTag('vip');
        $contact->setTag('customer_group', 'a');
        $alias = $contact->addAlias('anna@new.example', 'Anna neu', 'verified_reply');
        $contact->setPrimaryEmail($alias->email);

        $reloaded = $storage->contacts()->findByEmail('anna@new.example');
        self::assertNotNull($reloaded);
        self::assertSame($contact->id, $reloaded->id);
        self::assertSame('anna@new.example', $reloaded->primaryEmail);
        self::assertSame('b2b', $reloaded->metadata->get('classification'));
        self::assertTrue($reloaded->hasTag('vip'));
        self::assertTrue($reloaded->hasTag('customer_group'));
        self::assertTrue($reloaded->hasTag('customer_group', 'a'));
        self::assertSame('a', $reloaded->getTagValue('customer_group'));

        $reloaded->setTag('customer_group', 'b');
        self::assertFalse($reloaded->hasTag('customer_group', 'a'));
        self::assertTrue($reloaded->hasTag('customer_group', 'b'));
        $reloaded->removeTag('vip');
        self::assertFalse($reloaded->hasTag('vip'));
        self::assertSame(['customer_group' => 'b'], $reloaded->tags());
    }

    public function testContactIdContainsReadableEmailSlug(): void
    {
        $storage = new SqliteStorage(new PDO('sqlite::memory:'));

        $contact = $storage->contacts()->create('Alias+Sales@XY.DE', 'Alias');

        self::assertMatchesRegularExpression(
            '/^contact-alias_sales_at_xy_de-[a-f0-9]{8}$/',
            $contact->id,
        );
    }

    public function testContactsCanBeIterated(): void
    {
        $storage = new SqliteStorage(new PDO('sqlite::memory:'));
        $storage->contacts()->create('bernd@example.com', 'Bernd');
        $storage->contacts()->create('anna@example.com', 'Anna');

        $emails = [];
        foreach ($storage->contacts() as $contact) { $emails[] = $contact->primaryEmail; }

        self::assertSame(['anna@example.com', 'bernd@example.com'], $emails);
    }

    public function testMailHistoryIsAlwaysNewestFirstAndFiltersPreserveOrder(): void
    {
        $storage = new SqliteStorage(new PDO('sqlite::memory:'));
        $contact = $storage->contacts()->create('anna@example.com', 'Anna');

        $old = $this->mail('old', 'Old notice', '2026-01-10T09:00:00+00:00');
        $new = $this->mail('new', 'Newsletter September', '2026-09-10T09:00:00+00:00');
        $middle = $this->mail('middle', 'Newsletter May', '2026-05-10T09:00:00+00:00');

        // Deliberately insert out of chronological order. The API contract is mail-date DESC, not insertion order.
        $storage->recordHistory($contact->id, $old, 'outgoing', 'Sent');
        $storage->recordHistory($contact->id, $new, 'outgoing', 'Sent');
        $storage->recordHistory($contact->id, $middle, 'outgoing', 'Sent');
        $storage->tagSet('message', $new->messageId(), 'newsletter', '2026-09');
        $storage->tagSet('message', $middle->messageId(), 'newsletter', '2026-05');

        self::assertSame(
            ['Newsletter September', 'Newsletter May', 'Old notice'],
            array_map(static fn($entry) => $entry->subject, iterator_to_array($contact->mailHistory())),
        );

        $newsletters = iterator_to_array($contact->mailHistory(0, HistoryFilter::tag('newsletter')));
        self::assertSame(['Newsletter September', 'Newsletter May'], array_map(static fn($entry) => $entry->subject, $newsletters));
        self::assertSame('2026-09', $newsletters[0]->getTagValue('newsletter'));

        self::assertSame(
            ['Newsletter September'],
            array_map(
                static fn($entry) => $entry->subject,
                iterator_to_array($contact->mailHistory(1, HistoryFilter::tag('newsletter'))),
            ),
        );

        self::assertSame(
            ['Newsletter September'],
            array_map(
                static fn($entry) => $entry->subject,
                iterator_to_array($contact->mailHistory(0, HistoryFilter::from(new DateTimeImmutable('2026-06-01T00:00:00+00:00')))),
            ),
        );

        self::assertSame(
            ['Newsletter May', 'Old notice'],
            array_map(
                static fn($entry) => $entry->subject,
                iterator_to_array($contact->mailHistory(0, HistoryFilter::to(new DateTimeImmutable('2026-06-01T00:00:00+00:00')))),
            ),
        );

        self::assertSame(
            ['Newsletter September', 'Newsletter May'],
            array_map(
                static fn($entry) => $entry->subject,
                iterator_to_array($contact->mailHistory(0, HistoryFilter::subjectContains('Newsletter'))),
            ),
        );
    }

    public function testCustomHistoryFilterCanStopIteration(): void
    {
        $storage = new SqliteStorage(new PDO('sqlite::memory:'));
        $contact = $storage->contacts()->create('anna@example.com', 'Anna');
        $storage->recordHistory($contact->id, $this->mail('one', 'One', '2026-09-10T09:00:00+00:00'), 'incoming', 'INBOX');
        $storage->recordHistory($contact->id, $this->mail('two', 'Two', '2026-08-10T09:00:00+00:00'), 'incoming', 'INBOX');
        $storage->recordHistory($contact->id, $this->mail('three', 'Three', '2026-07-10T09:00:00+00:00'), 'incoming', 'INBOX');

        $visited = [];
        $filter = HistoryFilter::callback(static function ($entry) use (&$visited): HistoryFilterResult {
            $visited[] = $entry->subject;
            return $entry->subject === 'Two' ? HistoryFilterResult::Stop : HistoryFilterResult::Match;
        });

        $result = iterator_to_array($contact->mailHistory(0, $filter));

        self::assertSame(['One'], array_map(static fn($entry) => $entry->subject, $result));
        self::assertSame(['One', 'Two'], $visited);
    }

    public function testStorageRejectsAnotherAccount(): void
    {
        $storage = new SqliteStorage(new PDO('sqlite::memory:'));
        $storage->bindAccount('account-1');
        $this->expectException(\RuntimeException::class);
        $storage->bindAccount('account-2');
    }

    public function testProcessedMarkerIsReserved(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        MailActions::schedule()->addFlag(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed']);
    }

    private function mail(string $id, string $subject, string $date): Email
    {
        return Email::received(
            [
                'from' => ['sender@example.com'],
                'to' => ['anna@example.com'],
                'subject' => [$subject],
                'message-id' => ['<' . $id . '@example.com>'],
                'date' => [$date],
            ],
            new Body(''),
            [],
            $id,
            [],
        );
    }
}
