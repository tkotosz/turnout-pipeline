<?php

declare(strict_types=1);

namespace Pipeline;

/**
 * What `Construct::validateAll()` and `Construct::validateEach()` give when anything failed: one
 * domain error holding every problem, by the position it came from (the part, or the item).
 * PHPStan knows what it can hold (`Invalid<NameTooShort|EmailInvalid>`). A BrokenPipe is never
 * inside: something broken is not a validation problem, and is given as it is.
 *
 * @template-covariant TErr of DomainError
 */
final readonly class Invalid implements DomainError
{
    /** @param non-empty-array<int, TErr> $errors by position: the part (validateAll) or the item (validateEach) */
    #[NoThrow]
    public function __construct(public array $errors)
    {
    }
}
