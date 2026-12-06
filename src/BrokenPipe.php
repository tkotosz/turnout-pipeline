<?php

declare(strict_types=1);

namespace Pipeline;

/**
 * What an exception thrown by a step becomes: a domain error on the error track, holding the
 * exception and the step it came from, so nothing escapes a pipeline unhandled. An exception
 * thrown by an error handler is not caught: handling errors is the last line of defence.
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
