<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Content;

/** @internal Structured output for AiMail::ai_reply(). */
final readonly class ResponseMailDraft
{
    public function __construct(
        public bool $answerable,
        public string $markdown,
        public string $reason,
    ) {
    }
}
