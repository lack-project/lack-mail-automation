<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

use Lack\MailAutomation\Content\AiMailDraft;
use Phore\MailClient\Attachment;
use Phore\MailClient\Email;

/** Explicit handler result: pass, complete, manual review, or scheduled operations. */
final class MailActions implements MailAction
{
    /** @var list<array{type:string,args:array}> */
    private array $actions = [];

    private function __construct(private string $mode)
    {
    }

    /**
     * Start a schedule executed after the handler succeeds and contacts commit.
     *
     * @example return MailActions::schedule()->sendReply('Thank you.')->moveTo('handled');
     * @see MailAutomation::register()
     */
    public static function schedule(): self
    {
        return new self('actions');
    }

    /** Continue routing. @example return MailActions::pass(); @see self::schedule() */
    public static function pass(): self
    {
        return new self('pass');
    }

    /** Finish without mail operations. @example return MailActions::complete(); @see self::schedule() */
    public static function complete(): self
    {
        return new self('complete');
    }

    /** Request manual review. @example return MailActions::actionRequired(); @see self::complete() */
    public static function actionRequired(): self
    {
        return new self('action_required');
    }

    public function isPass(): bool
    {
        return $this->mode === 'pass';
    }

    public function isComplete(): bool
    {
        return $this->mode === 'complete';
    }

    public function isActionRequired(): bool
    {
        return $this->mode === 'action_required';
    }

    public function items(): array
    {
        return $this->actions;
    }

    private function queue(string $type, array $args): self
    {
        if ($this->mode !== 'actions') {
            throw new \LogicException('pass(), complete() and actionRequired() cannot contain scheduled actions.');
        }
        $this->actions[] = ['type' => $type, 'args' => $args];
        return $this;
    }

    /**
     * Add an application IMAP flag; engine status flags are reserved.
     * @throws \InvalidArgumentException For an engine status flag.
     * @example return MailActions::schedule()->addFlag('customer');
     * @see self::removeFlag()
     */
    public function addFlag(string $flag): self
    {
        self::assertApplicationFlag($flag);
        return $this->queue('addFlag', [$flag]);
    }

    /**
     * Remove an application IMAP flag after the handler returns.
     * @throws \InvalidArgumentException For an engine status flag.
     * @example return MailActions::schedule()->removeFlag('needs_documents');
     * @see self::addFlag()
     */
    public function removeFlag(string $flag): self
    {
        self::assertApplicationFlag($flag);
        return $this->queue('removeFlag', [$flag]);
    }

    private static function assertApplicationFlag(string $flag): void
    {
        if (trim($flag) === '' || in_array($flag, MailAutomation::DEFAULT_AUTOMATION_FLAGS, true)) {
            throw new \InvalidArgumentException('Invalid or reserved automation flag: ' . $flag);
        }
    }

    /**
     * Move to a configured managed-folder alias. Reprocess defers handling to the next run.
     * @example return MailActions::schedule()->moveTo('customers');
     * @see self::moveToRaw()
     */
    public function moveTo(string $folderAlias, bool $reprocess = false): self
    {
        return $this->queue('moveTo', [$folderAlias, $reprocess]);
    }

    /**
     * Move to an exact existing IMAP folder.
     * @example return MailActions::schedule()->moveToRaw('Archive/2026');
     * @see self::moveTo()
     */
    public function moveToRaw(string $folder, bool $reprocess = false): self
    {
        return $this->queue('moveToRaw', [$folder, $reprocess]);
    }

    /**
     * Schedule a message for an explicitly authorized recipient.
     *
     * Saves a draft unless a DraftSender is configured. No I/O occurs here.
     * @throws \InvalidArgumentException When no recipient is set.
     * @example return MailActions::schedule()->sendMail($initialContact);
     * @see DraftSender
     */
    public function sendMail(Email $mail): self
    {
        if ([...$mail->to(), ...$mail->cc(), ...$mail->bcc()] === []) {
            throw new \InvalidArgumentException('A scheduled message requires at least one recipient.');
        }
        return $this->queue('sendMail', [$mail]);
    }

    /**
     * Schedule a reply with optional immutable attachments.
     *
     * Saves a draft by default; dry-run saves a recipient-free preview.
     * @param list<Attachment> $attachments Original or generated attachments.
     * @throws \InvalidArgumentException When an attachment has the wrong type.
     * @example return MailActions::schedule()->sendReply('Your document.', [$document]);
     * @see self::sendMail()
     */
    public function sendReply(string $markdown, array $attachments = []): self
    {
        foreach ($attachments as $attachment) {
            if (!$attachment instanceof Attachment) {
                throw new \InvalidArgumentException('Reply attachments must be Attachment objects.');
            }
        }
        return $this->queue('sendReply', $attachments === []
            ? [$markdown] : [$markdown, array_values($attachments)]);
    }

    /**
     * Schedule an AI draft for the configured DraftSender, or save it by default.
     * @example return $mail->ai_reply($prompt)->send();
     * @see AiMailDraft::send()
     */
    public function sendAiMailDraft(AiMailDraft $draft): self
    {
        return $this->queue('sendAiMailDraft', [$draft]);
    }

    /**
     * Save an AI draft without sending.
     * @example return $mail->ai_reply($prompt)->draft();
     * @see AiMailDraft::draft()
     */
    public function saveAiMailDraft(AiMailDraft $draft): self
    {
        return $this->queue('saveAiMailDraft', [$draft]);
    }
}
