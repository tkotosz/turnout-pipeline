<?php

declare(strict_types=1);

namespace Pipeline;

/** No pipeline of a `Construct::choose()` took the input. */
final readonly class NoneAccepted implements DomainError
{
}
