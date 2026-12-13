<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Content;

/** @internal Structured output for AiMail::ai_mail(). */
final readonly class GeneratedMailDraft
{
    public function __construct(
        public bool $answerable,
        public string $to,
        public string $subject,
        public string $markdown,
        public string $reason,
    ) {
    }
}
