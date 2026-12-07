<?php

declare(strict_types=1);

namespace Turnout\Tests\Fixtures\Rules\Named;

use Turnout\BrokenPipe;
use Turnout\Pipeline;

final class Email {}

// a wrong next step: an Email step after a string
Pipeline::named('Wrong')->pipe(static fn (string $s): int => strlen($s))->pipe(static fn (Email $e): string => 'x');

// a pipeline from a string given where one from an int is wanted
/** @param Pipeline<int, string, never> $p */
function wantsInt(Pipeline $p): void {}
wantsInt(Pipeline::named('Show')->pipe(/** @throws void */ static fn (string $s): string => $s));

// no pipeError before a step: nothing to handle yet
Pipeline::named('Nothing yet')->pipeError(static fn (BrokenPipe $e): string => 'x');
