<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Tkotosz\NoThrow\NoThrow;

/**
 * A report saying there is nothing new yet. A step waiting for input (following a log, polling
 * an API) yields it from time to time, so that a `Stop` can reach it while nothing comes.
 */
final readonly class Waiting implements Report
{
    #[NoThrow]
    public function __construct()
    {
    }
}
