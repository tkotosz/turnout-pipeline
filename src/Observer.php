<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Throwable;
use Turnout\Pipeline\Description\StepDescription;

/**
 * Told about every step and handler a run goes through, as it goes: where tracing plugs in.
 * A run has no observer unless one is given (`$pipeline->run($input, $observer)`).
 */
interface Observer
{
    public function started(StepDescription $step, mixed $input): void;

    /** The step gave a value or a domain error. */
    public function gave(StepDescription $step, mixed $output): void;

    /**
     * The step threw: the exception becomes a BrokenPipe, unless the step is marked NoThrow (then
     * it leaves the run).
     */
    public function failed(StepDescription $step, Throwable $exception): void;
}
