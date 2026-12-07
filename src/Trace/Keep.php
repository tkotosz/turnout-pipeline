<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Trace;

/** Which runs a Traces keeps. */
enum Keep
{
    /** every run */
    case Every;

    /** a run where something broke (a step threw), or that did not end with a value (an error left, or thrown) */
    case Failures;
}
