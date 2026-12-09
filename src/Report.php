<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/**
 * An effect that only tells (Progress is one): nothing answers it, a run's trace does not keep
 * it (but for the last Progress of each step), and AnswersBy does not list it as asked.
 *
 * @extends Effect<null>
 */
interface Report extends Effect
{
}
