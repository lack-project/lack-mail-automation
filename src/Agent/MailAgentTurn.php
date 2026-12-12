<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Agent;

use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\Contact;
use Lack\MailAutomation\Content\AiMailDraft;
use Phore\AiHarness\Content\AiDocument;
use Phore\AiHarness\Content\ContentType;
use Phore\AiHarness\PromptType\MultiPrompt;
use Phore\AiHarness\ToolType\CallbackTool;
use Phore\AiHarness\ToolType\RecoverableToolException;
use RuntimeException;

/**
 * One incoming mail in a persistent agent case. Tools stage at most one
 * outcome; only the automation engine saves drafts and commits the turn.
 */
final class MailAgentTurn
{
    private ?array $decision = null;

    /** @param array<string,array<string,mixed>> $artifacts Previously published artifacts. */
    public function __construct(
        public readonly AiMail $mail,
        public readonly string $caseId,
        public readonly string $recipient,
        public readonly Contact $contact,
        private array $artifacts = [],
    ) {
    }

    /** @return list<CallbackTool> Generic case-scoped tools. */
    public function tools(): array
    {
        return [
            new CallbackTool(
                fn (): string => json_encode(
                    $this->mail->conversationSummary(),
                    JSON_THROW_ON_ERROR,
                ),
                'get_mail_history',
                'Read the actual observed Inbox/Sent history, not generated drafts.',
            ),
            new CallbackTool(
                function (string $id): string {
                    foreach ([...$this->mail->getHistory(), $this->mail->metadata] as $entry) {
                        if ($entry->id === $id) {
                            return $entry->content;
                        }
                    }
                    throw new RecoverableToolException('Unknown message ID in this case.');
                },
                'get_mail_body',
                'Read a complete observed mail by its ID from get_mail_history.',
            ),
            new CallbackTool(
                function (string $id): MultiPrompt {
                    foreach ($this->mail->getConversationAttachments() as $attachment) {
                        if ($attachment->getId() === $id
                            && ContentType::isSupported($attachment->contentType)) {
                            return new MultiPrompt([$attachment->toPromptType()]);
                        }
                    }
                    throw new RecoverableToolException('Unknown or unsupported case attachment.');
                },
                'get_attachment',
                'Read an actual attachment by its ID in the mail history.',
            ),
            new CallbackTool(
                function (string $markdown, string $artifact): string {
                    if (trim($markdown) === '') {
                        throw new RecoverableToolException('Reply body must not be empty.');
                    }
                    if ($artifact !== '') {
                        $this->artifact($artifact);
                    }
                    return $this->stage([
                        'kind' => 'reply', 'markdown' => $markdown, 'artifact' => $artifact,
                    ]);
                },
                'draft_reply',
                'Stage one reply to the verified applicant. Use an empty artifact for no attachment.',
                singleCall: true,
            ),
            new CallbackTool(
                function (string $subject, string $markdown, string $artifact): string {
                    if (trim($subject) === '' || preg_match('/[\r\n\x00]/', $subject)
                        || trim($markdown) === '') {
                        throw new RecoverableToolException('Invalid draft subject or body.');
                    }
                    if ($artifact !== '') {
                        $this->artifact($artifact);
                    }
                    return $this->stage([
                        'kind' => 'mail', 'subject' => $subject,
                        'markdown' => $markdown, 'artifact' => $artifact,
                    ]);
                },
                'draft_mail',
                'Stage a new draft only to the verified case recipient; no arbitrary recipients.',
                singleCall: true,
            ),
            new CallbackTool(
                function (string $result, string $artifact, string $evidence): string {
                    if (trim($result) === '' || trim($evidence) === '') {
                        throw new RecoverableToolException('Completion requires a result and evidence.');
                    }
                    $this->artifact($artifact);
                    return $this->stage([
                        'kind' => 'complete', 'result' => $result,
                        'artifact' => $artifact, 'evidence' => $evidence,
                    ]);
                },
                'complete_job',
                'Request completion with a published artifact and exact approval evidence from the current mail. The application validates it.',
                singleCall: true,
            ),
            new CallbackTool(
                fn (string $reason): string => $this->stage(['kind' => 'manual', 'reason' => $reason]),
                'manual_review',
                'Stop automation for this mail and request human review.',
                singleCall: true,
            ),
            new CallbackTool(
                fn (string $reason): string => $this->stage(['kind' => 'none', 'reason' => $reason]),
                'no_reply',
                'Finish the current turn without creating any draft.',
                singleCall: true,
            ),
        ];
    }

    public function decision(): ?array
    {
        return $this->decision;
    }

    public function artifacts(): array
    {
        return $this->artifacts;
    }

    /**
     * Publish immutable application-generated bytes in this contact's storage.
     * Changes persist only after successful processing; dry-run discards them.
     * Source versions are application-owned, e.g. a hash of the current DTO projection.
     *
     * @param string $name Public attachment name.
     * @param string $bytes Complete attachment bytes, at most 25 MB.
     * @param string $mediaType Attachment MIME type.
     * @param string|null $sourceVersion Version to compare on subsequent artifact() calls.
     * @return string The attachment name for draft and completion tools.
     * @throws RecoverableToolException If the name or content is invalid.
     * @example $turn->publishArtifact('dossier.pdf', $pdf, 'application/pdf', $profileHash);
     * @see self::artifact()
     */
    public function publishArtifact(
        string $name,
        string $bytes,
        string $mediaType,
        ?string $sourceVersion = null,
    ): string {
        $this->assertName($name);
        if ($bytes === '' || strlen($bytes) > 25_000_000) {
            throw new RecoverableToolException('Artifact is empty or exceeds the size limit: ' . $name);
        }
        $hash = hash('sha256', $bytes);
        $this->contact->getStorage()->write(
            'agent/' . $this->caseId . '/artifacts/' . $hash,
            $bytes,
        );
        $this->artifacts[$name] = [
            'hash' => $hash, 'mediaType' => $mediaType, 'sourceVersion' => $sourceVersion,
        ];
        return $name;
    }

    /**
     * Read exact published bytes, optionally requiring the current source version.
     * Passing a changed version rejects the artifact without changing stored data.
     *
     * @param string $name Previously published attachment name.
     * @param string|null $sourceVersion Current application version; null skips that check.
     * @return AiDocument Verified attachment bytes.
     * @throws RecoverableToolException If unknown, missing or from another source version.
     * @throws RuntimeException If stored bytes no longer match their published hash.
     * @example $pdf = $turn->artifact('dossier.pdf', $profileHash);
     * @see self::forgetArtifact()
     */
    public function artifact(string $name, ?string $sourceVersion = null): AiDocument
    {
        $record = $this->artifacts[$name] ?? null;
        if (!is_array($record)) {
            throw new RecoverableToolException('Unknown published artifact: ' . $name);
        }
        if ($sourceVersion !== null && ($record['sourceVersion'] ?? null) !== $sourceVersion) {
            throw new RecoverableToolException('Artifact source changed; render it again: ' . $name);
        }
        $storage = $this->contact->getStorage();
        $path = 'agent/' . $this->caseId . '/artifacts/' . $record['hash'];
        if (!$storage->exists($path)) {
            throw new RecoverableToolException('Published artifact is missing; render it again: ' . $name);
        }
        $bytes = $storage->read($path);
        if (hash('sha256', $bytes) !== $record['hash']) {
            throw new RuntimeException('Published artifact bytes changed: ' . $path);
        }
        return new AiDocument($bytes, $name, $record['mediaType']);
    }

    /**
     * Remove an artifact from the current turn's draft/completion choices.
     * Previously published bytes remain in contact storage.
     * Call this from prepareContact() when application data changed.
     *
     * @param string $name Artifact to invalidate; unknown names are harmless.
     * @example $turn->forgetArtifact('dossier.pdf');
     * @see MailAgentAction::prepareContact()
     */
    public function forgetArtifact(string $name): void
    {
        unset($this->artifacts[$name]);
    }

    /**
     * Verify the current message directly replies to the latest actual Sent
     * message to this recipient, which contained the exact artifact bytes.
     * No generated or edited-but-unsent draft is accepted as evidence.
     * @example $turn->isReplyToSentArtifact('dossier.pdf');
     * @see self::artifact()
     */
    public function isReplyToSentArtifact(string $name): bool
    {
        $artifact = $this->artifact($name);
        $hash = hash('sha256', $artifact->rawData);
        $current = $this->mail->metadata;
        $latest = null;
        foreach ($this->mail->getHistory() as $entry) {
            if ($entry->direction !== 'outgoing'
                || array_map('strtolower', $entry->to) !== [$this->recipient]
                || $entry->cc !== []
                || ($entry->date ?? $entry->observedAt) > ($current->date ?? $current->observedAt)) {
                continue;
            }
            $latest = $entry;
        }
        if ($latest === null || $latest->messageId === null
            || $current->inReplyTo !== $latest->messageId) {
            return false;
        }
        $ids = array_column($latest->attachments, 'id');
        foreach ($this->mail->getConversationAttachments() as $document) {
            if (in_array($document->getId(), $ids, true)
                && $document->contentType === $artifact->contentType
                && hash('sha256', $document->rawData) === $hash) {
                return true;
            }
        }
        return false;
    }

    /** Build the staged applicant draft after the task has finished. */
    public function draft(): AiMailDraft
    {
        $decision = $this->decision;
        $reply = $decision['kind'] === 'reply';
        $draft = new AiMailDraft(
            source: $this->mail,
            markdown: $decision['markdown'],
            mode: $reply ? AiMailDraft::MODE_REPLY : AiMailDraft::MODE_MAIL,
            draftTo: $reply ? null : $this->recipient,
            draftSubject: $reply ? null : $decision['subject'],
            id: 'agent-draft:' . hash('sha256', $this->caseId . $this->mail->getId()),
        );
        if ($decision['artifact'] !== '') {
            $draft = $draft->attach($this->artifact($decision['artifact']));
        }
        return $draft;
    }

    private function stage(array $decision): string
    {
        if ($this->decision !== null) {
            throw new RecoverableToolException('A turn already has an outcome; finish the task.');
        }
        $this->decision = $decision;
        return 'Outcome staged. Finish this task; delivery happens only after validation.';
    }

    private function assertName(string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $name)) {
            throw new RecoverableToolException('Invalid artifact name: ' . $name);
        }
    }
}
