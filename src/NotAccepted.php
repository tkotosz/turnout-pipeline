<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/** What a guard step returns when a pipeline does not take its input: `Pipeline::choose()` tries the next one. */
final readonly class NotAccepted implements DomainError
{
    #[NoThrow]
    public function __construct(public string $reason = '')
    {
    }
}
