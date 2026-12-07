<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

/** A word checked: not empty, at most ten characters. A class, so it is shown by its name. */
final class CheckLength
{
    public function __invoke(Word $word): Word|Long|Empty_
    {
        return match (true) {
            $word->value === '' => new Empty_(),
            strlen($word->value) > 10 => new Long(),
            default => $word,
        };
    }
}
