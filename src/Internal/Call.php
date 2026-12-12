<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Closure;
use Generator;
use Throwable;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Observer;
use TypeError;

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
     * @param Closure(): mixed $call
     */
    public static function through(StepDescription $step, mixed $input, ?Observer $observer, Closure $call): mixed
    {
        $observer?->started($step, $input);
        try {
            $output = $call();
        } catch (Escaping $escaping) {
            // leaving the run from further in: the stage it went through failed with it
            $observer?->failed($step, $escaping->original);
            throw $escaping;
        } catch (Throwable $exception) {
            $observer?->failed($step, $exception);
            if ($step->noThrow) {
                throw new Escaping($exception);
            }

            return new Failed(new BrokenPipe($exception, $step->label, $step->name, self::hint($exception, $input)));
        }
        $observer?->gave($step, $output instanceof Failed ? $output->error : $output);

        return $output;
    }

    /**
     * A TypeError from being given a generator, or an effect: most likely the step before yields
     * effects and is not marked #[Effects], so its generator never ran and came on as a value.
     */
    private static function hint(Throwable $exception, mixed $input): ?string
    {
        if (!$exception instanceof TypeError) {
            return null;
        }

        return match (true) {
            $input instanceof Effect => sprintf(
                '%s is an effect, given on as a value: the step yielding it is not marked #[Effects]',
                ClassName::short($input::class),
            ),
            $input instanceof Generator => 'it was given a generator: ' . Driven::HINT,
            default => null,
        };
    }
}
