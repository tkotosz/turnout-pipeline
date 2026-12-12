<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Throwable;
use Tkotosz\NoThrow\NoThrow;

/**
 * What an exception thrown by a step, tee or error handler becomes: a domain error on the error
 * track, holding the exception and where it came from (`$step`: its class, its function, or the
 * closure's file and line; `$name`: the name it was given, if any), so nothing escapes a pipeline
 * unhandled. Code marked NoThrow is the exception: its claim is checked by PHPStan, and
 * if it throws after all, the run stops. A `hint` says what is likely missing, when the library
 * can tell (a step yielding effects not marked #[Effects]).
 */
final readonly class BrokenPipe implements DomainError
{
    #[NoThrow]
    public function __construct(
        public Throwable $exception,
        public string $step,
        public ?string $name = null,
        public ?string $hint = null,
    ) {
    }
}
