<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Test;

use DateTimeImmutable;
use Lack\MailAutomation\Agent\MailAgentTurn;
use Lack\MailAutomation\Analysis\MailActionMatcher;
use Lack\MailAutomation\Attributes\OnMailAction;
use Lack\MailAutomation\Contact;
use Lack\MailAutomation\Contact\ContactData;
use Lack\MailAutomation\Contact\ContactStorage;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\Content\AiMailDraft;
use Lack\MailAutomation\Folder;
use Lack\MailAutomation\MailAction;
use Lack\MailAutomation\MailActions;
use PHPUnit\Framework\TestCase;
use Phore\AiHarness\Content\AiContent;
use Lack\MailAutomation\MailContext;
use Phore\AiHarness\Tools\Mailbox\MailboxToolSet;
use Phore\MailClient\Body;
use Phore\Log\PhoreLogger;
use Phore\AiHarness\Content\AiMarkdown;
use Phore\AiHarness\ToolType\RecoverableToolException;
use Phore\MailClient\Email;
use Phore\MailClient\Internal\SyncTransport;
use Phore\MailClient\MailClient;
use Phore\ObjectStore\Driver\FileSystemObjectStoreDriver;
use Phore\ObjectStore\ObjectStore;

#[OnMailAction(condition: 'The current message asks for a profile update.')]
final class AiConditionAction
{
    public function __invoke(AiMail $mail): MailAction
    {
        return MailActions::complete();
    }
}

final class AiMailActionsTest extends TestCase
{
    public function testPublishedArtifactSurvivesTurnsAndRequiresCurrentSourceVersion(): void
    {
        $root = sys_get_temp_dir() . '/lack-artifact-test-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0700));
        try {
            $backend = new ObjectStore(new FileSystemObjectStoreDriver($root));
            $data = new ContactData('artifact-contact');
            $data->emailAddresses = ['user@example.org'];
            $mail = $this->mailContent();
            $makeTurn = static function (
                ContactStorage $storage,
                array $artifacts = [],
            ) use ($mail, $data): MailAgentTurn {
                $contact = new Contact($data, $storage);
                return new MailAgentTurn(
                    $mail, 'case-one', 'user@example.org', $contact, $artifacts,
                );
            };

            // Veröffentlichung ist zunächst nur innerhalb des aktuellen Turns sichtbar.
            $storage = new ContactStorage($backend, $data->uid);
            $turn = $makeTurn($storage);
            $turn->publishArtifact('dossier.pdf', '%PDF-original', 'application/pdf', 'profile-1');
            self::assertSame('%PDF-original', $turn->artifact('dossier.pdf', 'profile-1')->rawData);
            $path = 'agent/case-one/artifacts/' . hash('sha256', '%PDF-original');
            $fresh = new ContactStorage($backend, $data->uid);
            self::assertFalse($fresh->exists($path));
            $fresh->close();
            $records = $turn->artifacts();
            $storage->commit();
            $storage->close();

            // Ein neuer Turn benötigt nur Kontaktablage und technische Metadaten.
            $storage = new ContactStorage($backend, $data->uid);
            $next = $makeTurn($storage, $records);
            self::assertSame('%PDF-original', $next->artifact('dossier.pdf', 'profile-1')->rawData);
            try {
                $next->artifact('dossier.pdf', 'profile-2');
                self::fail('Changed profile must reject the old artifact.');
            } catch (RecoverableToolException $error) {
                self::assertStringContainsString('Artifact source changed', $error->getMessage());
            }

            // Invalidation sperrt die Auswahl, ohne veröffentlichte Bytes zu löschen.
            $next->forgetArtifact('dossier.pdf');
            self::assertSame([], $next->artifacts());
            self::assertTrue($storage->exists($path));
            $this->expectException(RecoverableToolException::class);
            $next->artifact('dossier.pdf');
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

    public function testMailConstructionExposesToolsWithoutReadingAnyBodyOrHistory(): void
    {
        $transport = $this->createMock(SyncTransport::class);
        $transport->expects(self::never())->method('select');
        $transport->expects(self::never())->method('search');
        $transport->expects(self::never())->method('part');
        $client = new MailClient($transport, 'lazy-contact', from: 'me@example.org');
        $original = Email::received(
            ['from' => ['user@example.org'], 'to' => ['me@example.org'], 'subject' => ['Source']],
            Body::lazy(static fn (): Body => throw new \LogicException('Unexpected body read.')),
            [],
            (new \Phore\MailClient\Internal\Reference('lazy-contact', 'INBOX', 7, 1))->encode(),
            [],
        );
        $context = new MailContext(
            $original, 'INBOX', 'incoming', null, PhoreLogger::GetInstance(), false, $client,
        );
        $mail = new AiMail($context);
        self::assertSame($original->id(), $mail->getId());
        self::assertInstanceOf(MailboxToolSet::class, $mail->mailbox);
        self::assertTrue($mail->ai_get_context()->hasToolSet(MailboxToolSet::class));

        // Unbekannter Kontakt darf auch nicht über eine direkte ID fremde Mails öffnen.
        $this->expectException(RecoverableToolException::class);
        $mail->mailbox->open(
            (new \Phore\MailClient\Internal\Reference('lazy-contact', 'INBOX', 7, 2))->encode(),
        );
    }

    public function testClassLevelAiConditionIsRegistered(): void
    {
        $matcher = new MailActionMatcher(new AiConditionAction());

        self::assertSame([Folder::Inbox], $matcher->folders());
    }

    public function testCurrentHarnessRuntimeOptionsAreAccepted(): void
    {
        $options = [
            'model' => 'gpt-5.4-mini',
            'max_output_tokens' => 4096,
            'max_callback_rounds' => 4,
            'compaction_threshold' => 100_000,
        ];

        $matcher = new MailActionMatcher(new AiConditionAction(), aiOptions: $options);

        self::assertSame([Folder::Inbox], $matcher->folders());
    }

    public function testInvalidHarnessRuntimeOptionIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MailActionMatcher(new AiConditionAction(), aiOptions: ['max_output_tokens' => 0]);
    }

    public function testAiMailDraftIsSeparateContentAndSchedulesOnlyOnSend(): void
    {
        $draft = new AiMailDraft(
            source: $this->mailContent(),
            markdown: 'Hallo Welt',
            mode: AiMailDraft::MODE_REPLY,
            id: 'reply-1',
            aliases: ['ersteAntwort'],
            instructions: 'Kurz und freundlich formulieren.',
        );

        self::assertInstanceOf(AiContent::class, $draft);
        self::assertSame('reply-1', $draft->getId());
        self::assertContains('ersteAntwort', $draft->getAliases());
        self::assertContains('draft', $draft->getAliases());
        $detached = $draft->withContext();
        self::assertSame($draft->getId(), $detached->getId());
        self::assertFalse($detached->ai_get_context()->hasToolSet(MailboxToolSet::class));
        self::assertTrue($draft->ai_get_context()->hasToolSet(MailboxToolSet::class));

        $action = $draft->send();

        self::assertSame('sendAiMailDraft', $action->items()[0]['type']);
        self::assertSame($draft, $action->items()[0]['args'][0]);
    }

    public function testAiMailDraftAttachmentKeepsMailIdentity(): void
    {
        $draft = new AiMailDraft(
            source: $this->mailContent(),
            markdown: 'Anbei der Entwurf.',
            mode: AiMailDraft::MODE_MAIL,
            draftTo: 'user@example.org',
            draftSubject: 'Entwurf',
            id: 'mail-1',
        );
        $document = AiMarkdown::fromRaw(
            '# CV',
            fileName: 'cv.md',
            id: 'cv-1',
        );

        $delivery = $draft->attach($document);
        self::assertInstanceOf(AiMailDraft::class, $delivery);
        self::assertSame('mail-1', $delivery->getId());

        $action = $delivery->send();

        self::assertSame('sendAiMailDraft', $action->items()[0]['type']);
        self::assertSame($delivery, $action->items()[0]['args'][0]);
        self::assertSame('mail-1', $draft->getId());
    }

    public function testActionRejectsEmptyCondition(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new OnMailAction('');
    }

    private function mailContent(): AiMail
    {
        $client = new MailClient($this->createStub(SyncTransport::class), 'test-source', from: 'me@example.org');
        $original = Email::received(
            [
                'from' => ['user@example.org'],
                'to' => ['me@example.org'],
                'subject' => ['Need help'],
                'message-id' => ['<current@example.org>'],
            ],
            new Body('Current body'),
            [],
            (new \Phore\MailClient\Internal\Reference('test-source', 'INBOX', 7, 1))->encode(),
            [],
        );
        $context = new MailContext(
            $original, 'INBOX', 'incoming', null, PhoreLogger::GetInstance(), false, $client,
        );
        return new AiMail($context);
    }
}
