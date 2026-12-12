<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Generator;
use LogicException;
use Throwable;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Observer;
use Turnout\Pipeline\ObservesEffects;

/**
 * @internal A step, action or handler marked #[Effects] run: each effect its generator yields
 * answered and sent back in, what it returns given. And the hint for one that yields effects
 * without the mark.
 */
final class Driven
{
    /** What to do when a step that may yield effects is not marked. */
    public const string HINT =
        'if the step before yields effects (progress, questions), mark its __invoke() #[Effects]';

    public static function run(mixed $generator, StepDescription $step, ?Observer $observer, ?Answers $answers): mixed
    {
        if (!$generator instanceof Generator) {
            throw new LogicException(sprintf(
                '%s is marked #[Effects] but gave %s, not a generator',
                ClassName::short($step->label),
                get_debug_type($generator),
            ));
        }
        while ($generator->valid()) {
            $effect = $generator->current();
            if (!$effect instanceof Effect) {
                throw new LogicException(sprintf(
                    '%s yielded %s, not an Effect: a step marked #[Effects] yields only effects',
                    ClassName::short($step->label),
                    get_debug_type($effect),
                ));
            }
            try {
                $answer = $answers?->answer($effect);
            } catch (Throwable $exception) {
                // answering broke (the terminal gone), not the step: a BrokenPipe of the step,
                // even one marked NoThrow; the generator is left, its `finally` runs when it goes
                return new BrokenPipe($exception, $step->label, $step->name);
            }
            if ($observer instanceof ObservesEffects) {
                $observer->effect($step, $effect, $answer);
            }
            $generator->send($answer);
        }

        return $generator->getReturn();
    }

    /**
     * What an action not marked #[Effects] gave: a generator would never run (an action's value is
     * not used), so it is a BrokenPipe saying so.
     */
    public static function unmarked(mixed $given, StepDescription $step): mixed
    {
        if (!$given instanceof Generator) {
            return $given;
        }

        return new BrokenPipe(
            new LogicException(sprintf(
                '%s gave a generator, which never runs: an action is run for what it does',
                ClassName::short($step->label),
            )),
            $step->label,
            $step->name,
            'if it yields effects (progress, questions), mark its __invoke() #[Effects]',
        );
    }
}
