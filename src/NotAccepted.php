<?php

declare(strict_types=1);

namespace Pipeline;

/** What a guard step returns when a pipeline does not take its input: `Construct::choose()` tries the next one. */
final readonly class NotAccepted implements DomainError
{
    #[NoThrow]
    public function __construct(public string $reason = '')
    {
    }
}
