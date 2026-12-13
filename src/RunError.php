<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

final class RunError
{
    public function __construct(
        public readonly string $folder,
        public readonly ?string $messageId,
        public readonly \Throwable $error,
    ) {
    }
}

