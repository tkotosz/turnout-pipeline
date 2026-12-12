<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

/** Two words: what an all makes its parts' values into. */
final readonly class WordPair
{
    public function __construct(public Word $first, public Word $second)
    {
    }
}
