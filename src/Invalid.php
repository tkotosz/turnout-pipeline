<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Tkotosz\NoThrow\NoThrow;

/**
 * What `Pipeline::validateAll()` and `Pipeline::validateEach()` give when anything failed: one
 * domain error holding every problem, by where it came from: the part's name, or the item's
 * position.
 * PHPStan knows what it can hold (`Invalid<NameTooShort|EmailInvalid>`). A BrokenPipe is never
 * inside: something broken is not a validation problem, and is given as it is.
 *
 * @template-covariant TErr of DomainError
 */
final readonly class Invalid implements DomainError
{
    /**
     * @param non-empty-array<array-key, TErr> $errors by the part's name (validateAll) or the item's position
     *     (validateEach)
     */
    #[NoThrow]
    public function __construct(public array $errors)
    {
    }
}
