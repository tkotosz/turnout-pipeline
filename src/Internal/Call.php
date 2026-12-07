<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Observer;

/**
 * @internal The one place every step, handler and construct runs through: the observer is told,
 * and the one rule for exceptions is kept.
 */
final class Call
{
    /**
     * Runs a stage's call: what it gave, or, when it threw, a BrokenPipe on the error track. A
     * stage marked NoThrow is the exception: its exception leaves the run (see Escaping).
     *
     * @param \Closure(): mixed $call
     */
    public static function through(StepDescription $step, mixed $input, ?Observer $observer, \Closure $call): mixed
    {
        $observer?->started($step, $input);
        try {
            $output = $call();
        } catch (Escaping $escaping) {
            // leaving the run from further in: the stage it went through failed with it
            $observer?->failed($step, $escaping->original);
            throw $escaping;
        } catch (\Throwable $exception) {
            $observer?->failed($step, $exception);
            if ($step->noThrow) {
                throw new Escaping($exception);
            }

            return new Failed(new BrokenPipe($exception, $step->label, $step->name));
        }
        $observer?->gave($step, $output instanceof Failed ? $output->error : $output);

        return $output;
    }
}
