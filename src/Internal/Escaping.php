<?php

declare(strict_types=1);

namespace Pipeline\Internal;

/**
 * @internal An exception leaving the run: thrown by a step, tee, combining function or handler
 * marked NoThrow (the claim was wrong). The stages around it let it through (they turn only
 * their own callables' exceptions into a BrokenPipe); the pipeline the run started from throws
 * the original.
 */
final class Escaping extends \RuntimeException
{
    public function __construct(public readonly \Throwable $original)
    {
        parent::__construct($original->getMessage(), 0, $original);
    }
}
