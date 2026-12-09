<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Tkotosz\NoThrow\NoThrow;

/**
 * The answer to a report when whoever watches the run wants the step to end (Ctrl+C on a console):
 *
 *     if ((yield from Ask::for(new LogLine($line))) instanceof Stop) {
 *         return $tails->close(new Followed($lines, stopped: true));
 *     }
 *
 * A step that can stop early checks for it, closes what it opened and returns its value. A step
 * that cannot ignores it (`yield new Progress(...)` drops the answer).
 */
final readonly class Stop
{
    #[NoThrow]
    public function __construct()
    {
    }
}
