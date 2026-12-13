<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

final class FolderRegistration
{
    public function __construct(private MailAutomation $automation, private Folder|string $folder)
    {
    }

    public function addAutomation(
        callable $matches,
        callable $handle,
        int $priority = 0,
        ?string $automationId = null,
        bool $active = true,
    ): MailAutomation {
        $this->automation->register($this->folder, $matches, $handle, $priority, $automationId, $active);
        return $this->automation;
    }
}

