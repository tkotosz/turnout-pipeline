<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

/** Makes a pipeline: a class whose __invoke() takes nothing and returns one. */
final class ShortWord
{
    /** @return Pipeline<Word, string, NotAccepted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Word::class, 'A short word')
            ->pipe(static fn (Word $w): Word|NotAccepted => strlen($w->value) > 3 ? new NotAccepted() : $w)
            ->pipe(static fn (Word $w): string => 'short');
    }
}
