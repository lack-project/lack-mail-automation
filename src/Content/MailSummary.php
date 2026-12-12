<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Content;

use DateTimeImmutable;

/** Read-only metadata and complete body of a message fetched during this turn. */
final readonly class MailSummary
{
    public function __construct(
        public string $id,
        public ?string $messageId,
        public string $subject,
        public array $from,
        public array $to,
        public array $cc,
        public ?DateTimeImmutable $date,
        public DateTimeImmutable $observedAt,
        public string $direction,
        public array $references,
        public ?string $inReplyTo,
        public string $content,
        public string $summary,
        public array $attachments,
        public bool $complete,
        public ?string $serverId = null,
        public array $bcc = [],
    ) {
    }

    /**
     * Return the chronological index without duplicating complete message bodies.
     *
     * The summary is a labelled source excerpt, not a stored AI interpretation.
     * @return array<string,mixed> Envelope, excerpt and attachment identifiers.
     * @example $index = $mail->metadata->summaryData();
     * @see AiMail::conversationSummary()
     */
    public function summaryData(): array
    {
        return [
            'id' => $this->id,
            'messageId' => $this->messageId,
            'subject' => $this->subject,
            'from' => $this->from,
            'to' => $this->to,
            'cc' => $this->cc,
            'bcc' => $this->bcc,
            'date' => $this->date?->format(DATE_ATOM),
            'observedAt' => $this->observedAt->format(DATE_ATOM),
            'direction' => $this->direction,
            'references' => $this->references,
            'inReplyTo' => $this->inReplyTo,
            'summary' => $this->summary,
            'attachments' => $this->attachments,
            'complete' => $this->complete,
        ];
    }
}
