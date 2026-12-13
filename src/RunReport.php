<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

final class RunReport
{
    public int $processed = 0;
    public int $skipped = 0;
    public int $attempted = 0;
    public int $previewed = 0;
    public int $unmatched = 0;
    public int $actionRequired = 0;
    public int $draftsCreated = 0;
    /** @var list<RunError> */
    private array $errors = [];

    public function addError(string $folder, ?string $messageId, \Throwable $error): void
    {
        $this->errors[] = new RunError($folder, $messageId, $error);
    }

    /** @return list<RunError> */
    public function errors(): array
    {
        return $this->errors;
    }
    public function successful(): bool
    {
        return $this->errors === [];
    }
}
