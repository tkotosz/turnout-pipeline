<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/**
 * Something a step asks of whoever runs it, in the middle of the step: a report (how far it is)
 * or a question. A step marked #[Effects] yields them (`yield from Ask::for($question)`); the
 * run's Answers answers each, and the answer goes back into the step.
 *
 * An application's own question implements it with the type of its answer
 * (`@implements Effect<bool>`). The template is invariant: an answer of another type is an error.
 *
 * @template TAnswer what an answer is (null for a report, which needs none)
 */
interface Effect
{
}
