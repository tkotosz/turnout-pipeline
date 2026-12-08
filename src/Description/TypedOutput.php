<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Description;

/**
 * A step that says what it gives, for its description: a generic class whose type parameters
 * only its object knows (a route reading its parameters' types from its pattern gives
 * `Matched<array{id: int}>`, where its `__invoke()` says `Matched<TParams>`). The type is written
 * as in PHPDoc, classes by their full names. Only describing reads it: the run does not.
 */
interface TypedOutput
{
    public function outputType(): string;
}
