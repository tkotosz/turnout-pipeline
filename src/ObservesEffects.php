<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Turnout\Pipeline\Description\StepDescription;

/** An observer also told about every effect a step yields, and the answer it got. */
interface ObservesEffects extends Observer
{
    /** @param Effect<*> $effect */
    public function effect(StepDescription $step, Effect $effect, mixed $answer): void;
}
