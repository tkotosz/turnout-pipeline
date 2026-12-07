<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\DomainError;

/**
 * @internal A domain error on the error track, while a pipeline runs. The track is kept apart
 * from the type: a pipeline's input, or a value a tee passes on, may itself be a domain error
 * object (a pipeline used as an error handler starts from the error it takes) and is still on
 * the value track. What a pipeline nested as a step or a handler ends with is sorted by type, as
 * a callable's result is: a domain error it ends with goes on the outer error track.
 */
final readonly class Failed
{
    public function __construct(public DomainError $error)
    {
    }

    /** What a step, a tee or a handler gave: a domain error goes on the error track. */
    public static function ifError(mixed $given): mixed
    {
        return $given instanceof DomainError ? new self($given) : $given;
    }
}
