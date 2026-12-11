<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Own;

use Turnout\Pipeline\DomainError;

/** An application's own error named as one of the library's (`Invalid`): its own class, not the library's. */
final readonly class Invalid implements DomainError
{
}
