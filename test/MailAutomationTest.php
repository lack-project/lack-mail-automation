<?php
declare(strict_types=1);
namespace Lack\MailAutomation\Test;

use Lack\MailAutomation\Analysis\HarnessLogAdapter;
use Lack\MailAutomation\Cli\MailConsoleFormat;
use Lack\MailAutomation\DraftSender;
use Lack\MailAutomation\Folder;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\MailActions;
use Lack\MailAutomation\MailAutomation;
use Lack\MailAutomation\MailContext;
use Phore\ObjectStore\ObjectStore;
use Phore\ObjectStore\Driver\FileSystemObjectStoreDriver;
use Phore\ObjectStore\Driver\ObjectStoreDriver;
use Phore\ObjectStore\Type\ObjectStoreObject;
use Phore\AiHarness\Logging\LogEvent;
use Phore\Log\Driver\PhoreConsoleLoggerDriver;
use Phore\Log\LogLevelEnum;
use Phore\Log\PhoreLogger;
use Phore\MailClient\Email;
use Phore\MailClient\Internal\SyncTransport;
use Phore\MailClient\Internal\PagedTransport;
use Phore\MailClient\MailClient;
use PHPUnit\Framework\TestCase;

final class MailAutomationTest extends TestCase
{
    private ObjectStore $objectStore;
    private string $objectStoreRoot;

    protected function setUp(): void
    {
        $this->objectStoreRoot = sys_get_temp_dir() . '/lack-automation-' . bin2hex(random_bytes(8));
        if (!mkdir($this->objectStoreRoot, 0700)) {
            throw new \RuntimeException('Cannot create test object store: ' . $this->objectStoreRoot);
        }
        $this->objectStore = new ObjectStore(new FileSystemObjectStoreDriver($this->objectStoreRoot));
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->objectStoreRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->objectStoreRoot);
    }

    public function testCheckDoesNotProcessMailOrLeaveProbeState(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 1, $this->headers('person@example.org', 'me@example.org', 'check@example.org'));
        $before = $transport->messages;
        $calls = 0;
        $automation->register(
            Folder::Inbox,
            static fn (Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls++;
                return MailActions::complete();
            },
            automationId: 'preflight',
        );

        $automation->check();

        self::assertSame(0, $calls);
        self::assertSame($before, $transport->messages);
        $objects = [];
        $this->objectStore->walk(static function (ObjectStoreObject $object) use (&$objects): bool {
            $objects[] = $object->getObjectId();
            return true;
        });
        self::assertSame([], $objects);
    }

    public function testRunRejectsUnavailableStorageBeforeHandlingMail(): void
    {
        $transport = new TestSyncTransport();
        $transport->addMessage('INBOX', 1, $this->headers('person@example.org', 'me@example.org', 'blocked@example.org'));
        $driver = $this->createStub(ObjectStoreDriver::class);
        $driver->method('has')->willReturn(false);
        $driver->method('put')->willThrowException(new \RuntimeException('ObjectStore write denied'));
        $automation = new MailAutomation(
            new MailClient($transport, 'check-failure', from: 'me@example.org'),
            new ObjectStore($driver),
        );
        $calls = 0;
        $automation->register(
            Folder::Inbox,
            static fn (Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls++;
                return MailActions::complete();
            },
            automationId: 'preflight',
        );

        try {
            $automation->run();
            self::fail('The run must reject inaccessible storage before processing.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('ObjectStore write denied', $error->getMessage());
        }

        self::assertSame(0, $calls);
        self::assertSame([], $transport->messages['INBOX'][1]);
    }

    public function testNormalIncomingFlowRunsRuleAndMarksMessageProcessed(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 1, $this->headers(
            from: 'customer@example.org',
            to: 'me@example.org',
            messageId: 'incoming-1@example.org',
        ));

        $calls = 0;
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls++;
                self::assertSame('incoming', $context->direction);
                self::assertNull($context->contact);
                self::assertFalse($context->contactAmbiguous);
                return MailActions::schedule()->addFlag('classified');
            },
            automationId: 'normal-flow',
        );

        $report = $automation->run();

        self::assertTrue($report->successful());
        self::assertSame(1, $report->processed);
        self::assertSame(1, $calls);
        self::assertContains('classified', $transport->messages['INBOX'][1]);
        self::assertContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'], $transport->messages['INBOX'][1]);

        $second = $automation->run();
        self::assertTrue($second->successful());
        self::assertSame(0, $second->processed);
        self::assertSame(1, $second->skipped);
        self::assertSame(1, $calls);
    }

    public function testSingleRunProcessesTheNextUnprocessedMessage(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('Sent', 1, $this->headers(
            from: 'me@example.org',
            to: 'customer@example.org',
            messageId: 'sent@example.org',
        ));
        foreach ([1, 2, 3] as $uid) {
            $transport->addMessage('INBOX', $uid, $this->headers(
                from: 'customer@example.org',
                to: 'me@example.org',
                messageId: 'incoming-' . $uid . '@example.org',
            ));
        }
        $transport->messages['INBOX'][1] = [MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed']];
        $calls = [];
        $automation->register(
            Folder::Inbox,
            static fn (Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls[] = $mail->messageId();
                return MailActions::complete();
            },
            automationId: 'single-run',
        );

        $first = $automation->run(singleRun: true);
        self::assertTrue($first->successful());
        self::assertSame([], $transport->messages['Sent'][1]);
        self::assertSame(1, $first->processed);
        self::assertSame(['<incoming-2@example.org>'], $calls);
        self::assertNotContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'], $transport->messages['INBOX'][3]);

        $second = $automation->run(singleRun: true);
        self::assertTrue($second->successful());
        self::assertSame(1, $second->processed);
        self::assertSame(['<incoming-2@example.org>', '<incoming-3@example.org>'], $calls);
        self::assertSame(0, $automation->run(singleRun: true)->processed);
    }

    public function testSingleDryRunStopsEvenWhenNextMessageDoesNotMatch(): void
    {
        [$automation, $transport] = $this->fixture();
        foreach ([1, 2] as $uid) {
            $transport->addMessage('INBOX', $uid, $this->headers(
                from: 'customer@example.org',
                to: 'me@example.org',
                messageId: 'dry-' . $uid . '@example.org',
            ));
        }
        $seen = [];
        $automation->register(
            Folder::Inbox,
            static function (Email $mail, MailContext $context) use (&$seen): bool {
                $seen[] = $mail->messageId();
                return false;
            },
            static fn (Email $mail, MailContext $context): MailAction => MailActions::complete(),
            automationId: 'single-unmatched',
        );

        $report = $automation->run(dryRun: true, singleRun: true);
        self::assertTrue($report->successful());
        self::assertSame(0, $report->processed);
        self::assertSame(1, $report->attempted);
        self::assertSame(1, $report->unmatched);
        self::assertSame(0, $report->draftsCreated);
        self::assertSame(['<dry-1@example.org>'], $seen);
        self::assertSame([], $transport->messages['INBOX'][1]);

        $automation->run(dryRun: true, singleRun: true);
        self::assertSame(['<dry-1@example.org>', '<dry-1@example.org>'], $seen);

        $automation->run(singleRun: true);
        $automation->run(singleRun: true);
        self::assertSame([
            '<dry-1@example.org>', '<dry-1@example.org>',
            '<dry-1@example.org>', '<dry-1@example.org>',
        ], $seen);
    }

    public function testConsoleLogGroupsMessagesAndOmitsRepeatedTechnicalContext(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lack-log-');
        self::assertIsString($path);
        try {
            $driver = new PhoreConsoleLoggerDriver($path, false);
            $driver->setFormatter(new MailConsoleFormat());
            $driver->setMinSeverity(LogLevelEnum::INFO);
            $logger = new PhoreLogger($driver);
            $transport = new TestSyncTransport();
            $client = new MailClient($transport, 'test-account', from: 'me@example.org');
            $automation = new MailAutomation($client, $this->objectStore, logger: $logger);
            foreach ([1, 2] as $uid) {
                $transport->addMessage('INBOX', $uid, $this->headers(
                    from: 'customer@example.org',
                    to: 'me@example.org',
                    messageId: 'message-' . $uid . '@example.org',
                ));
            }
            $automation->register(
                Folder::Inbox,
                static fn (Email $mail, MailContext $context): bool => $mail->messageId() === '<message-1@example.org>',
                static fn (Email $mail, MailContext $context): MailAction => MailActions::schedule()->sendReply('Draft answer'),
                automationId: 'draft-reply',
            );

            $report = $automation->run();
            $output = file_get_contents($path);
            self::assertIsString($output);
            self::assertTrue($report->successful());
            self::assertSame(2, $report->attempted);
            self::assertSame(1, $report->draftsCreated);
            self::assertSame(1, $report->unmatched);
            self::assertStringContainsString('MAIL #001 | INBOX', $output);
            self::assertStringContainsString('MAIL #002 | INBOX', $output);
            self::assertStringContainsString('From:    customer@example.org', $output);
            self::assertStringContainsString('Subject: Test message-1@example.org', $output);
            self::assertStringContainsString('Routing    draft-reply', $output);
            self::assertStringContainsString('Action     Draft saved', $output);
            self::assertStringContainsString('RESULT  DRAFT CREATED', $output);
            self::assertStringContainsString('RESULT  NO MATCH', $output);
            self::assertLessThan(strpos($output, 'MAIL #002'), strpos($output, 'RESULT  DRAFT CREATED'));
            self::assertStringNotContainsString('messageId=', $output);
            self::assertStringNotContainsString('automationId=', $output);
            self::assertStringNotContainsString('<message-1@example.org>', $output);
            self::assertStringNotContainsString('Evaluate automation', $output);
        } finally {
            unlink($path);
        }
    }

    public function testHarnessAdapterLogsMetadataWithoutArgumentsOrGeneratedText(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lack-ai-log-');
        self::assertIsString($path);
        try {
            $driver = new PhoreConsoleLoggerDriver($path, false);
            $driver->setFormatter(new MailConsoleFormat());
            $driver->setMinSeverity(LogLevelEnum::INFO);
            $log = (new PhoreLogger($driver))->scope('mailAutomation')->scope('message')->scope('ai');
            $adapter = new HarnessLogAdapter($log);
            $adapter->log(new LogEvent('test-model', 'skill_loaded', context: [
                'entries' => [
                    ['skill' => 'dossier-erstellen', 'status' => 'ok'],
                ],
                'status' => 'ok',
            ]));
            $adapter->log(new LogEvent('test-model', 'tool_start', context: [
                'tool' => 'render_dossier',
                'args' => ['private' => 'confidential tool input'],
            ]));
            $adapter->log(new LogEvent('test-model', 'text_delta', message: 'confidential generated text'));
            $output = file_get_contents($path);
            self::assertIsString($output);
            self::assertStringContainsString('Skill      dossier-erstellen', $output);
            self::assertStringContainsString('Tool       render_dossier', $output);
            self::assertStringNotContainsString('confidential', $output);
        } finally {
            unlink($path);
        }
    }

    public function testProcessingErrorContainsOperationAndMessageContext(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 11, $this->headers(
            from: 'sender@example.org',
            to: 'me@example.org',
            messageId: 'failed@example.org',
        ));

        $cause = new \RuntimeException('request failed: Empty response');
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use ($cause): MailAction {
                throw $cause;
            },
            automationId: 'failing-rule',
        );

        $report = $automation->run();

        self::assertFalse($report->successful());
        self::assertCount(1, $report->errors());
        self::assertContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['error'], $transport->messages['INBOX'][11]);
        self::assertNotContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'], $transport->messages['INBOX'][11]);
        $error = $report->errors()[0]->error;
        self::assertSame($cause, $error->getPrevious());
        self::assertSame(
            'Message processing failed: request failed: Empty response Processing context: operation="process incoming message", folder="INBOX", message-id="<failed@example.org>", from="sender@example.org", date="2026-02-19T10:15:00+00:00", subject="Test failed@example.org".',
            $error->getMessage(),
        );
    }

    public function testDryRunIsVisibleInContextAndCanBeRepeatedWithoutMarkingMail(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 1, $this->headers(
            from: 'customer@example.org',
            to: 'me@example.org',
            messageId: 'dry-run@example.org',
        ));

        $calls = 0;
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                self::assertTrue($context->dryRun);
                $calls++;
                return MailActions::complete();
            },
            automationId: 'dry-run',
        );

        self::assertSame(1, $automation->run(dryRun: true)->processed);
        self::assertSame(1, $automation->run(dryRun: true)->processed);
        self::assertSame(2, $calls);
        self::assertNotContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'], $transport->messages['INBOX'][1]);
    }

    public function testDryRunCreatesRecipientFreeDraftWithoutMarkingSource(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 14, $this->headers(
            from: 'customer@example.org',
            to: 'me@example.org',
            messageId: 'dry-preview@example.org',
        ));
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context): MailAction {
                return MailActions::schedule()->sendReply('Preview answer');
            },
            automationId: 'preview-draft',
        );
        $report = $automation->run(dryRun: true, singleRun: true);
        self::assertTrue($report->successful());
        self::assertSame(1, $report->draftsCreated);
        self::assertCount(1, $transport->messages['Drafts']);
        self::assertNotContains('\\Answered', $transport->messages['INBOX'][12]);
        $transport->select('Drafts');
        $draft = (new MailClient($transport, 'test-account', from: 'me@example.org'))->peek(
            (new \Phore\MailClient\Internal\Reference(
                'test-account', 'Drafts', $transport->validity, (int)array_key_first($transport->messages['Drafts']),
            ))->encode(),
        );
        self::assertStringStartsWith('[DRY RUN] ', $draft->subject());
        self::assertSame([], [...$draft->to(), ...$draft->cc(), ...$draft->bcc()]);
        self::assertStringContainsString('customer@example.org', $draft->body()->text());
        self::assertStringContainsString('Preview answer', $draft->body()->text());
        self::assertNotContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'], $transport->messages['INBOX'][14]);
    }

    public function testReplyHeadersDoNotInventAContactOrAlias(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('Sent', 5, $this->headers(
            from: 'me@example.org',
            to: 'old-address@example.org',
            messageId: 'sent-1@example.org',
        ));
        $transport->addMessage('INBOX', 10, $this->headers(
            from: 'new-address@example.org',
            to: 'me@example.org',
            messageId: 'reply-1@example.org',
            inReplyTo: 'sent-1@example.org',
        ));
        $calls = 0;
        $automation->register(
            Folder::Inbox,
            static fn (Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls++;
                self::assertNull($context->contact);
                self::assertFalse($context->contactAmbiguous);
                return MailActions::complete();
            },
            automationId: 'reply-flow',
        );

        $report = $automation->run();

        self::assertTrue($report->successful());
        self::assertSame(1, $calls);
        self::assertSame(1, $report->processed);
        self::assertSame([], $transport->messages['Sent'][5]);
    }

    public function testActionRequiredBlocksFurtherProcessingUntilFlagIsCleared(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 2, $this->headers(
            from: 'unknown@example.org',
            to: 'me@example.org',
            messageId: 'reply-missing@example.org',
            inReplyTo: 'missing@example.org',
        ));

        $calls = 0;
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls++;
                self::assertNull($context->contact);
                self::assertFalse($context->contactAmbiguous);
                return MailActions::actionRequired();
            },
            automationId: 'missing-outgoing',
        );

        $first = $automation->run();
        self::assertTrue($first->successful());
        self::assertSame(1, $calls);
        self::assertContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['actionRequired'], $transport->messages['INBOX'][2]);
        self::assertNotContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'], $transport->messages['INBOX'][2]);

        $transport->select('INBOX', true);
        $transport->flag(2, '\\Flagged', true);
        $blocked = $automation->run();
        self::assertTrue($blocked->successful());
        self::assertSame(1, $blocked->skipped);
        self::assertSame(1, $calls);

        $transport->select('INBOX', true);
        $transport->flag(2, MailAutomation::DEFAULT_AUTOMATION_FLAGS['actionRequired'], false);
        $retried = $automation->run();
        self::assertTrue($retried->successful());
        self::assertSame(2, $calls);
        self::assertContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['actionRequired'], $transport->messages['INBOX'][2]);
    }

    public function testUnmatchedMessageIsRetriedWithoutAFlagChange(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 4, $this->headers(
            from: 'customer@example.org',
            to: 'me@example.org',
            messageId: 'unmatched@example.org',
        ));

        $matches = false;
        $calls = 0;
        $automation->register(
            Folder::Inbox,
            static function (Email $mail, MailContext $context) use (&$matches): bool {
                return $matches;
            },
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls++;
                return MailActions::complete();
            },
            automationId: 'retry-unmatched',
        );

        $first = $automation->run();

        self::assertTrue($first->successful());
        self::assertSame(0, $first->processed);
        self::assertSame(1, $first->skipped);
        self::assertSame(0, $calls);
        self::assertNotContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'], $transport->messages['INBOX'][4]);

        $matches = true;
        $second = $automation->run();

        self::assertTrue($second->successful());
        self::assertSame(1, $second->processed);
        self::assertSame(1, $calls);
        self::assertContains(MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'], $transport->messages['INBOX'][4]);
    }

    public function testPassFallsThroughByPriorityAndDuplicateIdsAreRejected(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 3, $this->headers(
            from: 'customer@example.org',
            to: 'me@example.org',
            messageId: 'priority@example.org',
        ));

        $calls = [];
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls[] = 'high';
                return MailActions::pass();
            },
            priority: 100,
            automationId: 'high',
        );
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static function (Email $mail, MailContext $context) use (&$calls): MailAction {
                $calls[] = 'normal';
                return MailActions::schedule()->addFlag('handled');
            },
            priority: 0,
            automationId: 'normal',
        );

        self::assertTrue($automation->run()->successful());
        self::assertSame(['high', 'normal'], $calls);
        self::assertContains('handled', $transport->messages['INBOX'][3]);

        $this->expectException(\InvalidArgumentException::class);
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static fn(Email $mail, MailContext $context): MailAction => MailActions::complete(),
            automationId: 'normal',
        );
    }

    public function testSendReplySavesDraftByDefault(): void
    {
        [$automation, $transport] = $this->fixture();
        $transport->addMessage('INBOX', 12, $this->headers(
            from: 'customer@example.org',
            to: 'me@example.org',
            messageId: 'draft-reply@example.org',
        ));
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static fn(Email $mail, MailContext $context): MailAction => MailActions::schedule()->sendReply('Draft answer'),
            automationId: 'draft-reply',
        );

        self::assertTrue($automation->run()->successful());
        self::assertCount(1, $transport->messages['Drafts']);
        $transport->select('Drafts');
        $draftUid = (int)array_key_first($transport->messages['Drafts']);
        $draft = (new MailClient($transport, 'test-account', from: 'me@example.org'))->peek(
            (new \Phore\MailClient\Internal\Reference('test-account', 'Drafts', $transport->validity, $draftUid))->encode(),
        );
        self::assertStringStartsWith('Draft answer', $draft->body()->markdown());
    }

    public function testSendReplyUsesConfiguredSenderInsteadOfSavingDraft(): void
    {
        $transport = new TestSyncTransport();
        $client = new MailClient($transport, 'test-account', from: 'me@example.org');
        $sender = new class implements DraftSender {
            public ?Email $sent = null;
            public function send(Email $draft): void { $this->sent = $draft; }
        };
        $automation = new MailAutomation($client, $this->objectStore, sender: $sender);
        $transport->addMessage('INBOX', 13, $this->headers(
            from: 'customer@example.org',
            to: 'me@example.org',
            messageId: 'sent-reply@example.org',
        ));
        $automation->register(
            Folder::Inbox,
            static fn(Email $mail, MailContext $context): bool => true,
            static fn(Email $mail, MailContext $context): MailAction => MailActions::schedule()->sendReply('Sent answer'),
            automationId: 'sent-reply',
        );

        self::assertTrue($automation->run()->successful());
        self::assertNotNull($sender->sent);
        self::assertStringStartsWith('Sent answer', $sender->sent->body()->markdown());
        self::assertCount(0, $transport->messages['Drafts']);
        self::assertContains('\\Answered', $transport->messages['INBOX'][13]);

        $objects = [];
        $this->objectStore->walk(static function (ObjectStoreObject $object) use (&$objects): bool {
            $objects[] = $object->getObjectId();
            return true;
        });
        self::assertSame([], $objects);
    }

    public function testUncertainDeliveryCannotBeRepeatedByExplicitRetry(): void
    {
        $transport = new TestSyncTransport();
        $client = new MailClient($transport, 'test-account', from: 'me@example.org');
        $sender = new class implements DraftSender {
            public int $calls = 0;

            public function send(Email $draft): void
            {
                $this->calls++;
                throw new \RuntimeException('Delivery acknowledgement lost.');
            }
        };
        $automation = new MailAutomation($client, $this->objectStore, sender: $sender);
        $transport->addMessage('INBOX', 21, $this->headers(
            from: 'customer@example.org',
            to: 'me@example.org',
            messageId: 'uncertain-send@example.org',
        ));
        $automation->register(
            Folder::Inbox,
            static fn (Email $mail, MailContext $context): bool => true,
            static fn (Email $mail, MailContext $context): MailAction =>
                MailActions::schedule()->sendReply('Answer'),
            automationId: 'uncertain-send',
        );

        self::assertFalse($automation->run()->successful());
        self::assertSame(1, $sender->calls);

        // Auch nach einem Neustart darf ein Retry den unklaren Versand nicht wiederholen.
        $retry = new MailAutomation(
            new MailClient($transport, 'test-account', from: 'me@example.org'),
            $this->objectStore,
            sender: $sender,
        );
        $retry->register(
            Folder::Inbox,
            static fn (Email $mail, MailContext $context): bool => true,
            static fn (Email $mail, MailContext $context): MailAction =>
                MailActions::schedule()->sendReply('Answer'),
            automationId: 'uncertain-send',
        );
        $reference = new \Phore\MailClient\Internal\Reference(
            'test-account', 'INBOX', $transport->validity, 21,
        );
        $retry->runMail($reference->encode());
        self::assertSame(1, $sender->calls);
        self::assertNotContains(
            MailAutomation::DEFAULT_AUTOMATION_FLAGS['processed'],
            $transport->messages['INBOX'][21],
        );

        $objects = [];
        $this->objectStore->walk(static function (ObjectStoreObject $object) use (&$objects): bool {
            $objects[] = $object->getObjectId();
            return true;
        });
        self::assertNotSame([], $objects);
    }

    /** @return array{MailAutomation, TestSyncTransport} */
    private function fixture(): array
    {
        $transport = new TestSyncTransport();
        $client = new MailClient($transport, 'test-account', from: 'me@example.org');
        return [new MailAutomation($client, $this->objectStore), $transport];
    }

    private function headers(
        string $from,
        string $to,
        string $messageId,
        ?string $inReplyTo = null,
    ): string {
        $headers = [
            'From: ' . $from,
            'To: ' . $to,
            'Subject: Test ' . $messageId,
            'Date: Thu, 19 Feb 2026 10:15:00 +0000',
            'Message-ID: <' . $messageId . '>',
        ];
        if ($inReplyTo !== null) {
            $headers[] = 'In-Reply-To: <' . $inReplyTo . '>';
        }
        return implode("\r\n", $headers) . "\r\n\r\n";
    }
}

final class TestSyncTransport implements SyncTransport, PagedTransport
{
    public string $folder = 'INBOX';
    public int $validity = 7;
    /** @var array<string,array<int,list<string>>> */
    public array $messages = ['INBOX' => [], 'Sent' => [], 'Drafts' => []];
    /** @var array<string,array<int,string>> */
    public array $rawMessages = ['INBOX' => [], 'Sent' => [], 'Drafts' => []];
    /** @var array<string,array<int,string>> */
    private array $headers = ['INBOX' => [], 'Sent' => [], 'Drafts' => []];
    /** @var array<string,array<int,array<string,string>>> */
    private array $bodyParts = ['INBOX' => [], 'Sent' => [], 'Drafts' => []];

    public function addMessage(string $folder, int $uid, string $headers, array $flags = []): void
    {
        $this->messages[$folder] ??= [];
        $this->headers[$folder] ??= [];
        $this->messages[$folder][$uid] = $flags;
        $this->headers[$folder][$uid] = $headers;
    }

    public function select(string $folder, bool $write = false): array
    {
        if (!isset($this->messages[$folder])) {
            throw new \RuntimeException('Missing folder: ' . $folder);
        }
        $this->folder = $folder;
        return ['uidvalidity' => $this->validity, 'uidnext' => max([0, ...array_keys($this->messages[$folder])]) + 1];
    }

    public function folderExists(string $folder): bool
    {
        return isset($this->messages[$folder]);
    }

    public function createFolder(string $folder): void
    {
        $this->messages[$folder] ??= [];
        $this->headers[$folder] ??= [];
        $this->bodyParts[$folder] ??= [];
        $this->rawMessages[$folder] ??= [];
    }

    public function search(array $criteria): array
    {
        if (isset($criteria['messageId'])) {
            return array_values(array_filter(
                array_keys($this->messages[$this->folder]),
                fn(int $uid): bool => str_contains(
                    $this->headers[$this->folder][$uid] ?? '',
                    'Message-ID: ' . $criteria['messageId'],
                ),
            ));
        }
        return array_keys($this->messages[$this->folder]);
    }

    public function syncFlags(array $uids): array
    {
        return array_intersect_key($this->messages[$this->folder], array_flip($uids));
    }

    public function metadata(int $uid): array
    {
        if (!isset($this->messages[$this->folder][$uid])) {
            throw new \RuntimeException('Message no longer exists.');
        }
        $parts = $this->bodyParts[$this->folder][$uid] ?? [];
        $bodyStructure = ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, '7BIT', 0, 0];
        if (isset($parts['1'], $parts['2'])) {
            $bodyStructure = [
                ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, 'BASE64', strlen($parts['1']), 0],
                ['TEXT', 'HTML', ['CHARSET', 'UTF-8'], null, null, 'BASE64', strlen($parts['2']), 0],
                'ALTERNATIVE',
            ];
        } elseif (isset($parts['1'])) {
            $bodyStructure = ['TEXT', 'PLAIN', ['CHARSET', 'UTF-8'], null, null, 'BASE64', strlen($parts['1']), 0];
        }
        return [
            'UID' => $uid,
            'FLAGS' => $this->messages[$this->folder][$uid],
            'BODYSTRUCTURE' => $bodyStructure,
        ];
    }

    public function part(int $uid, string $section, int $maxBytes): string
    {
        if ($section === 'HEADER') {
            return $this->headers[$this->folder][$uid] ?? '';
        }
        return $this->bodyParts[$this->folder][$uid][$section] ?? '';
    }

    public function readPart(int $uid, string $section, int $offset, int $length): string
    {
        return substr($this->part($uid, $section, 25_000_000), $offset, $length);
    }

    public function checkAccess(string $folder): array
    {
        if (!$this->folderExists($folder)) {
            throw new \RuntimeException('Missing folder: ' . $folder);
        }
        return ['read' => true, 'write' => true, 'append' => true, 'flags' => true, 'reason' => null];
    }

    public function append(string $folder, string $mime): void
    {
        $uid = $this->messages[$folder] === [] ? 1 : max(array_keys($this->messages[$folder])) + 1;
        $this->messages[$folder][$uid] = ['\\Draft'];
        $this->rawMessages[$folder][$uid] = $mime;

        [$header, $body] = array_pad(explode("\r\n\r\n", $mime, 2), 2, '');
        $this->headers[$folder][$uid] = $header . "\r\n\r\n";
        $this->bodyParts[$folder][$uid] = [];

        if (preg_match('/Content-Type: multipart\/alternative; boundary="([^"]+)"/i', $header, $match) === 1) {
            $chunks = explode('--' . $match[1], $body);
            $part = 1;
            foreach ($chunks as $chunk) {
                $chunk = trim($chunk, "\r\n-");
                if ($chunk === '' || !str_contains($chunk, "\r\n\r\n")) { continue; }
                [, $encoded] = explode("\r\n\r\n", $chunk, 2);
                $this->bodyParts[$folder][$uid][(string)$part++] = trim($encoded);
            }
        } else {
            $this->bodyParts[$folder][$uid]['1'] = trim($body);
        }
    }

    public function flag(int $uid, string $flag, bool $add): void
    {
        $flags = $this->messages[$this->folder][$uid] ?? throw new \RuntimeException('Message no longer exists.');
        if ($add) {
            if (!in_array($flag, $flags, true)) {
                $flags[] = $flag;
            }
        } else {
            $flags = array_values(array_filter($flags, static fn(string $known): bool => $known !== $flag));
        }
        $this->messages[$this->folder][$uid] = $flags;
    }

    public function move(int $uid, string $folder): array
    {
        throw new \LogicException('Unexpected move.');
    }
}
