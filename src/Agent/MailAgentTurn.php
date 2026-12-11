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
    private bool $published = false;

    /** @param array<string,array<string,mixed>> $artifacts Previously published artifacts. */
    public function __construct(
        public readonly AiMail $mail,
        public readonly string $caseId,
        public readonly string $workspace,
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

    public function hasPublishedArtifacts(): bool
    {
        return $this->published;
    }

    /**
     * Read a trusted application-selected workspace file, never an arbitrary
     * path supplied by the model.
     * @example $markdown = $turn->readWorkspaceFile('dossier.md');
     * @see self::publishArtifact()
     */
    public function readWorkspaceFile(string $name): string
    {
        $this->assertName($name);
        $path = $this->workspace . '/' . $name;
        if (is_link($path) || !is_file($path) || filesize($path) > 2_000_000) {
            throw new RecoverableToolException('Missing or oversized workspace file: ' . $name);
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('Cannot read agent workspace file: ' . $path);
        }
        return $bytes;
    }

    /**
     * Publish immutable bytes generated by an application tool. Only published
     * artifacts may be attached to a draft or referenced by a completion.
     * @example $turn->publishArtifact('dossier.pdf', $pdf, 'application/pdf', 'dossier.md');
     * @see self::artifact()
     */
    public function publishArtifact(
        string $name,
        string $bytes,
        string $mediaType,
        ?string $sourceFile = null,
    ): string {
        $this->assertName($name);
        if ($bytes === '' || strlen($bytes) > 25_000_000) {
            throw new RecoverableToolException('Artifact is empty or exceeds the size limit.');
        }
        $hash = hash('sha256', $bytes);
        $sourceHash = $sourceFile === null ? null : hash(
            'sha256',
            $this->readWorkspaceFile($sourceFile),
        );
        $directory = $this->workspace . '/.artifacts';
        if (is_link($directory)
            || (!is_dir($directory) && !mkdir($directory, 0700) && !is_dir($directory))) {
            throw new RuntimeException('Cannot create protected artifact directory: ' . $directory);
        }
        $path = $directory . '/' . $hash;
        if (is_link($path)) {
            throw new RuntimeException('Artifact path must not be a symlink: ' . $path);
        }
        if (!is_file($path)) {
            if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
                throw new RuntimeException('Cannot publish artifact: ' . $path);
            }
            chmod($path, 0600);
        }
        if (hash_file('sha256', $path) !== $hash) {
            throw new RuntimeException('Artifact content mismatch: ' . $path);
        }
        $this->artifacts[$name] = [
            'hash' => $hash, 'mediaType' => $mediaType,
            'sourceFile' => $sourceFile, 'sourceHash' => $sourceHash,
        ];
        $this->published = true;
        return $name;
    }

    /** @throws RecoverableToolException If missing or stale. */
    public function artifact(string $name): AiDocument
    {
        $record = $this->artifacts[$name] ?? null;
        if (!is_array($record)) {
            throw new RecoverableToolException('Unknown published artifact: ' . $name);
        }
        if ($record['sourceFile'] !== null && hash(
            'sha256',
            $this->readWorkspaceFile($record['sourceFile']),
        ) !== $record['sourceHash']) {
            throw new RecoverableToolException('Artifact is stale; render the current source first.');
        }
        $path = $this->workspace . '/.artifacts/' . $record['hash'];
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('Published artifact is missing: ' . $path);
        }
        $bytes = file_get_contents($path);
        if ($bytes === false || hash('sha256', $bytes) !== $record['hash']) {
            throw new RuntimeException('Published artifact bytes changed: ' . $path);
        }
        return new AiDocument($bytes, $name, $record['mediaType']);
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
            throw new RecoverableToolException('Invalid case file or artifact name.');
        }
    }
}
