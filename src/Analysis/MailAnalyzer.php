<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Analysis;

use DateTimeImmutable;
use InvalidArgumentException;
use Lack\MailAutomation\Content\AiMail;
use Lack\MailAutomation\Content\MailSummary;
use Phore\AiHarness\AiOptions;
use Phore\AiHarness\Content\AiDocument;
use Phore\AiHarness\Content\AiDocumentFactory;
use Phore\AiHarness\Content\ContentType;
use Phore\Log\PhoreLogger;
use Phore\MailClient\Email;
use Phore\MailClient\MailboxFolder;
use Phore\MailClient\MailClient;
use RuntimeException;

/** Builds a fresh contact context from the mailbox without stored mail copies or AI analyses. */
final class MailAnalyzer
{
    private AiDocumentFactory $documents;

    /**
     * Configure source limits and the options used by subsequent AI calls.
     *
     * Building the context does not call an AI provider. Limits apply to the
     * complete selected correspondence and fail explicitly instead of truncating it.
     *
     * @param array<string,mixed> $aiOptions AI Harness runtime options.
     * @param int $maxAttachmentBytes Maximum bytes of one attachment.
     * @param int $maxTotalAttachmentBytes Maximum bytes of all selected attachments.
     * @param int $maxTextBytes Maximum UTF-8 body bytes of the selected correspondence.
     * @throws InvalidArgumentException For invalid options or nonpositive limits.
     * @example $analyzer = new MailAnalyzer(aiOptions: ['model' => 'gpt-5.4-mini']);
     * @see self::analyze()
     */
    public function __construct(
        private array $aiOptions = [],
        private int $maxAttachmentBytes = 10_000_000,
        private int $maxTotalAttachmentBytes = 20_000_000,
        private int $maxTextBytes = 1_000_000,
    ) {
        AiOptions::fromArray($aiOptions);
        if ($maxAttachmentBytes < 1 || $maxAttachmentBytes > 25_000_000
            || $maxTotalAttachmentBytes < 1 || $maxTextBytes < 1) {
            throw new InvalidArgumentException('Mail context byte limits must be positive; one attachment allows at most 25 MB.');
        }
        $this->documents = new AiDocumentFactory();
    }

    /**
     * Bind subsequent Harness diagnostics to the current message.
     * Explicit debug_log configuration takes precedence.
     *
     * @example $analyzer = $analyzer->withDefaultLogger($logger);
     * @see HarnessLogAdapter
     */
    public function withDefaultLogger(PhoreLogger $logger): self
    {
        if (array_key_exists('debug_log', $this->aiOptions)) {
            return $this;
        }
        $analyzer = clone $this;
        $analyzer->aiOptions['debug_log'] = new HarnessLogAdapter($logger->scope('ai'));
        return $analyzer;
    }

    /**
     * Read the current mail and all available direct correspondence with a contact.
     *
     * Every call reads Inbox, Sent and the additional folders from IMAP using
     * transient cursors. Drafts and deleted messages are excluded. Verified
     * contact aliases select messages across RFC threads; other participants
     * are excluded. Without a resolved contact only the current mail is used.
     * References remain message metadata and never select or persist a thread.
     *
     * @param list<string>|null $knownContactEmails Current CardDAV email addresses.
     * @param list<string> $historyFolders Additional exact IMAP folder names.
     * @throws InvalidArgumentException For invalid direction, aliases or folders.
     * @throws RuntimeException For unreadable, conflicting or oversized sources.
     * @example $mail = $analyzer->analyze($email, $client, 'incoming',
     *     knownContactEmails: $contact->getData()->emailAddresses);
     * @see AiMail::getHistory()
     */
    public function analyze(
        Email $mail,
        MailClient $client,
        string $direction,
        ?array $knownContactEmails = null,
        array $historyFolders = [],
    ): AiMail {
        if (!in_array($direction, ['incoming', 'outgoing'], true)) {
            throw new InvalidArgumentException('Mail context direction must be incoming or outgoing: ' . $direction);
        }
        $addresses = static fn (array $items): array => array_map(
            static fn ($item): string => strtolower($item->getAddress()),
            $items,
        );
        $own = strtolower($client->fromAddress()?->getAddress() ?? '');
        $aliases = [];
        foreach ($knownContactEmails ?? [] as $email) {
            if (!is_string($email) || !filter_var(trim($email), FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException('Contact history contains an invalid CardDAV email address.');
            }
            $aliases[] = strtolower(trim($email));
        }
        $aliases = array_values(array_unique($aliases));
        if ($knownContactEmails !== null
            && (!filter_var($own, FILTER_VALIDATE_EMAIL) || $aliases === [] || in_array($own, $aliases, true))) {
            throw new InvalidArgumentException('Contact history requires a mailbox address and distinct nonempty contact aliases.');
        }

        // Der aktuelle Kontakt bestimmt die Auswahl; kein früherer Index wird übernommen.
        $sources = function () use (
            $mail, $direction, $client, $knownContactEmails, $historyFolders, $addresses, $own, $aliases,
        ): \Generator {
            yield [$mail, $direction];
            if ($knownContactEmails !== null) {
                $folders = [$client->folder(MailboxFolder::Inbox), $client->folder(MailboxFolder::Sent)];
                foreach ($historyFolders as $folder) {
                    if (!is_string($folder) || trim($folder) === '') {
                        throw new InvalidArgumentException('Contact history requires nonempty IMAP folder names.');
                    }
                    $folders[] = strcasecmp($folder, 'INBOX') === 0 ? 'INBOX' : $folder;
                }
                foreach (array_unique($folders) as $folder) {
                    if ($folder === $client->folder(MailboxFolder::Drafts)) {
                        continue;
                    }
                    $cursor = null;
                    do {
                        $batch = $client->syncFolder($folder, $cursor, 500);
                        foreach ($batch->added as $candidate) {
                            if (array_intersect(['\\Draft', '\\Deleted'], $candidate->flags()) !== []) {
                                continue;
                            }
                            $from = $addresses($candidate->from());
                            $recipients = $addresses([...$candidate->to(), ...$candidate->cc(), ...$candidate->bcc()]);
                            $external = array_diff([...$from, ...$recipients], [$own]);
                            if (count($from) !== 1 || $external === [] || array_diff($external, $aliases) !== []) {
                                continue;
                            }
                            $incoming = in_array($from[0], $aliases, true) && in_array($own, $recipients, true);
                            $outgoing = $from === [$own] && array_intersect($recipients, $aliases) !== [];
                            if ($incoming || $outgoing) {
                                yield [$candidate, $incoming ? 'incoming' : 'outgoing'];
                            }
                        }
                        $cursor = $batch->nextCursor;
                    } while ($batch->hasMore);
                }
            }
        };

        // Vollständige Quellen laden; identische Kopien zählen nur einmal zum Kontext.
        $messages = [];
        $remainingAttachments = $this->maxTotalAttachmentBytes;
        $remainingText = $this->maxTextBytes;
        $observedAt = new DateTimeImmutable();
        foreach ($sources() as [$source, $sourceDirection]) {
            $body = $source->body()->text();
            if (preg_match('//u', $body) !== 1) {
                throw new RuntimeException('Cannot build mail context from invalid UTF-8 body: ' . ($source->id() ?? $source->messageId()));
            }
            $sourceData = [
                'messageId' => $source->messageId(),
                'subject' => $source->subject(),
                'from' => $addresses($source->from()),
                'to' => $addresses($source->to()),
                'cc' => $addresses($source->cc()),
                'bcc' => $addresses($source->bcc()),
                'date' => $source->date()?->format(DATE_ATOM),
                'direction' => $sourceDirection,
                'references' => $source->references(),
                'inReplyTo' => $source->inReplyTo(),
                'content' => $body,
            ];
            $identity = $source->messageId() ?? $source->id() ?? hash('sha256', json_encode($sourceData, JSON_THROW_ON_ERROR));
            $id = hash('sha256', $client->accountId() . "\0" . $identity);
            $duplicate = isset($messages[$id]);
            if (strlen($body) > ($duplicate ? $this->maxTextBytes : $remainingText)) {
                throw new RuntimeException('Contact history body byte limit exceeded at message: ' . $identity);
            }

            $attachments = [];
            $attachmentData = [];
            $bytesUsed = 0;
            $complete = true;
            foreach ($source->attachments() as $position => $attachment) {
                $budget = ($duplicate ? $this->maxTotalAttachmentBytes : $remainingAttachments) - $bytesUsed;
                if ($budget < 1) {
                    throw new RuntimeException('Contact history attachment byte limit exceeded at: ' . $attachment->filename());
                }
                $stream = $client->openAttachment($source, $attachment, min($this->maxAttachmentBytes, $budget));
                try {
                    $bytes = stream_get_contents($stream);
                } finally {
                    fclose($stream);
                }
                if ($bytes === false) {
                    throw new RuntimeException('Cannot read contact history attachment: ' . $attachment->filename());
                }
                $bytesUsed += strlen($bytes);
                $type = strtolower($attachment->mediaType());
                $supported = ContentType::isSupported($type);
                $complete = $complete && $supported;
                $contentId = 'attachment:' . $id . ':' . ($position + 1);
                $description = 'Attachment of ' . $identity . ': ' . $attachment->filename();
                $attachments[] = $supported
                    ? $this->documents->fromRaw($bytes, contentType: $type, fileName: $attachment->filename(),
                        description: $description, id: $contentId, aliases: [$attachment->filename()])
                    : new AiDocument($bytes, $attachment->filename(), $type, $description, id: $contentId);
                $attachmentData[] = [
                    'id' => $contentId, 'filename' => $attachment->filename(), 'mediaType' => $type,
                    'hash' => hash('sha256', $bytes), 'contentId' => $attachment->contentId,
                    'complete' => $supported,
                    'issue' => $supported ? null : 'Unsupported AI content type: ' . $type,
                ];
            }
            $fingerprint = hash('sha256', json_encode([$sourceData, $attachmentData], JSON_THROW_ON_ERROR));
            if ($duplicate) {
                if ($messages[$id]['fingerprint'] !== $fingerprint) {
                    throw new RuntimeException('Conflicting mailbox copies for message identity: ' . $identity);
                }
                continue;
            }

            $remainingText -= strlen($body);
            $remainingAttachments -= $bytesUsed;
            preg_match('/\A.{0,800}/us', $body, $excerpt);
            $metadata = new MailSummary(
                id: $id, messageId: $source->messageId(), subject: $source->subject(),
                from: $sourceData['from'], to: $sourceData['to'], cc: $sourceData['cc'],
                date: $source->date(), observedAt: $observedAt, direction: $sourceDirection,
                references: $source->references(), inReplyTo: $source->inReplyTo(),
                content: $body, summary: 'Body excerpt: ' . ($excerpt[0] ?? ''),
                attachments: $attachmentData, complete: $complete, serverId: $source->id(),
                bcc: $sourceData['bcc'],
            );
            $messages[$id] = compact('source', 'metadata', 'attachments', 'fingerprint');
        }

        // Alle Ansichten eines Turns verwenden denselben vollständig gelesenen Bestand.
        $targetId = array_key_first($messages);
        $summaries = array_column($messages, 'metadata');
        usort($summaries, static fn (MailSummary $a, MailSummary $b): int =>
            ($a->date ?? $a->observedAt) <=> ($b->date ?? $b->observedAt) ?: strcmp($a->id, $b->id));
        $allAttachments = array_merge(...array_column($messages, 'attachments'));
        $load = function (MailSummary $entry) use ($messages, $summaries, $allAttachments, &$load): AiMail {
            $item = $messages[$entry->id] ?? throw new RuntimeException('Unknown contact history message: ' . $entry->id);
            return new AiMail(
                original: $item['source'], metadata: $entry, attachments: $item['attachments'],
                conversationAttachments: $allAttachments,
                history: array_values(array_filter($summaries, static fn (MailSummary $other): bool => $other->id !== $entry->id)),
                aiOptions: $this->aiOptions, historyLoader: $load,
            );
        };
        return $load($messages[$targetId]['metadata']);
    }
}
