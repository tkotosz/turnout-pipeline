<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Rules\Answers;

use Turnout\Pipeline\Answer;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Progress;

/** @implements Effect<bool> */
final class Confirm implements Effect {}

Answer::to(Confirm::class, static fn (Confirm $q): bool => true);
Answer::to(Progress::class, static fn (Progress $p): null => null);
Answer::to(Confirm::class, static fn (Confirm $q): string => 'yes');
Answer::to(Confirm::class, static fn (Progress $p): bool => true);
