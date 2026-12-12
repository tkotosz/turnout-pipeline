<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use RuntimeException;
use Throwable;

/**
 * @internal An exception leaving the run: thrown by a step, tee or handler marked NoThrow (the
 * claim was wrong). The stages around it let it through (they turn only
 * their own callables' exceptions into a BrokenPipe); the pipeline the run started from throws
 * the original. It never leaves a run itself: it carries the original, and nothing else of it is
 * read.
 */
final class Escaping extends RuntimeException
{
    public function __construct(public readonly Throwable $original)
    {
    }
}
