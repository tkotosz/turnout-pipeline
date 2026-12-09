<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/**
 * An effect that only tells (Progress, Waiting, a line of a log): a run's trace does not keep it
 * (but for the last Progress of each step), and AnswersBy does not list it as asked.
 *
 * Its answer is null (go on) or Stop (whoever watches wants the step to end). A step that can stop
 * early asks for the answer (`yield from Ask::for($report)`) and checks it; one that cannot yields
 * the report and ignores the answer.
 *
 * @extends Effect<Stop>
 */
interface Report extends Effect
{
}
