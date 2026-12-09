<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Tkotosz\NoThrow\NoThrow;

/**
 * What a guard step returns when a pipeline does not take its input: `Pipeline::choose()` tries the next one.
 *
 * `$reason` is for people (`not POST /users`); `$because`, when the guard knows more, says why as
 * a value of its own, for whoever answers the `NoneAccepted` (a route whose path matched but not
 * its method: the framework answers 405). The library gives it no meaning.
 */
final readonly class NotAccepted implements DomainError
{
    #[NoThrow]
    public function __construct(public string $reason = '', public ?object $because = null)
    {
    }
}
