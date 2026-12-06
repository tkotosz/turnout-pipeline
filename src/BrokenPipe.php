<?php

declare(strict_types=1);

namespace Pipeline;

/**
 * What an exception thrown by a step, tee, combining function or error handler becomes: a domain
 * error on the error track, holding the exception and where it came from, so nothing escapes a
 * pipeline unhandled. Code marked NoThrow is the exception: its claim is checked by PHPStan, and
 * if it throws after all, the run stops.
 */
final readonly class BrokenPipe implements DomainError
{
    #[NoThrow]
    public function __construct(
        public \Throwable $exception,
        public string $step,
    ) {
    }
}
