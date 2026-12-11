<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Answers;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Observer;

/** @internal One stage of a pipeline: a step, a handler or a construct. */
interface Stage
{
    /**
     * Takes what the stage before gave (a value, or a domain error as Failed) and gives what comes
     * next; the observer and the answers (for the effects steps yield) go on to every stage inside.
     */
    public function run(mixed $value, ?Observer $observer, ?Answers $answers): mixed;

    public function describe(): StepDescription;

    /**
     * The stage with every class it names replaced by its object (or the pipeline it makes); itself when it
     * names none.
     */
    public function resolve(Resolving $resolving): Stage;

    /** @return list<class-string> the classes it names, still to be resolved, nested ones included */
    public function unresolved(): array;
}
