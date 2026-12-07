<?php

declare(strict_types=1);

namespace Turnout;

/** No pipeline of a `Construct::choose()` took the input. */
final readonly class NoneAccepted implements DomainError
{
}
