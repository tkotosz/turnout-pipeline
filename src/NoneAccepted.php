<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Tkotosz\NoThrow\NoThrow;

/** No pipeline of a `Pipeline::choose()` took the input: what each gave instead, in order. */
final readonly class NoneAccepted implements DomainError
{
    /** @param list<NotAccepted> $declined each choice's NotAccepted, in the order they were tried */
    #[NoThrow]
    public function __construct(public array $declined = [])
    {
    }
}
