<?php

declare(strict_types=1);

namespace Lack\MailAutomation;

/** Result returned by one automation handler; execution belongs to the engine. */
interface MailAction
{
    public function isPass(): bool;
    public function isComplete(): bool;
    public function isActionRequired(): bool;

    /** @return list<array{type:string,args:array}> Scheduled operations in execution order. */
    public function items(): array;
}
