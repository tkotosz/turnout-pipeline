<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/**
 * A step, tee or error handler that does not throw: on its class, its `__invoke`, a function, a
 * closure or an arrow function. PHPStan's own `@throws void` says the same, everywhere below.
 *
 * - A marked step adds no BrokenPipe to the pipeline's errors (PHPStan), and the viewer draws none.
 * - At runtime its exception, if the claim was wrong, is not turned into a BrokenPipe: it stops
 *   the run and is thrown, so the types never say less than what happens.
 * - A marked last handler of `BrokenPipe` leaves the pipeline with no error: nothing it throws
 *   needs a handler after it.
 * - PHPStan checks the claim (`turnout/phpstan-no-throw`, which `turnout/phpstan-extension`
 *   brings): a marked callable must not throw, nor call code that does not say it throws nothing
 *   (`#[NoThrow]`, `@throws void`); PHP's built-in functions are trusted, their stubs name what
 *   they throw.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
final class NoThrow
{
}
