<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Generator;

/**
 * Asks a question from a step marked #[Effects] and gives its answer, typed by the question:
 *
 *     $confirmed = yield from Ask::for(new ConfirmDeletion($names));   // bool|null
 *
 * null: nobody answered it (no terminal, no answer in the request, no answers given to the run).
 */
final class Ask
{
    /**
     * @template TEffect of Effect<*>
     * @param TEffect $effect
     * @return Generator<int, TEffect, mixed, template-type<TEffect, Effect, 'TAnswer'>|null>
     */
    public static function for(Effect $effect): Generator
    {
        /**
         * @var template-type<TEffect, Effect, 'TAnswer'>|null $answer what the run's Answers gave, checked by
         *     Answer::to()
         */
        $answer = yield $effect;

        return $answer;
    }
}
