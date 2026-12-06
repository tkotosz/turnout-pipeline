<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\Description\StepDescription;
use Pipeline\Observer;

/** @internal One stage of a pipeline: a step, a handler or a construct. */
interface Stage
{
    /**
     * Takes what the stage before gave (a value, or a domain error as Failed) and gives what comes
     * next.
     */
    public function run(mixed $value, ?Observer $observer): mixed;

    public function describe(): StepDescription;
}
