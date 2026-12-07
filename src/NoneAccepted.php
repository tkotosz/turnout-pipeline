<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/** No pipeline of a `Pipeline::choose()` took the input. */
final readonly class NoneAccepted implements DomainError
{
}
