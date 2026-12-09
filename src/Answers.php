<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/** Answers the effects a run's steps yield: given to the run (`run($input, $observer, $answers)`). */
interface Answers
{
    /**
     * @template T
     * @param Effect<T> $effect
     * @return T|null null: not answered (a question nobody here can answer), or a report to go on
     */
    public function answer(Effect $effect): mixed;
}
