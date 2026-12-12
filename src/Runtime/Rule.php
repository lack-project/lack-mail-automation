<?php

declare(strict_types=1);

namespace Lack\MailAutomation\Runtime;

use Lack\MailAutomation\Folder;

/** @internal One registered handler, ordered by priority then registration. */
final readonly class Rule
{
    public function __construct(
        public Folder|string $folder,
        public \Closure $matches,
        public \Closure $handle,
        public int $priority,
        public string $id,
        public bool $active,
        public ?string $flag,
        public int $order,
    ) {
    }
}

