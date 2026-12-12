<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Attribute;

/**
 * Marks a step, an action or a handler written as a generator yielding effects:
 *
 *     /** @return \Generator<int, ConfirmDeletion|Progress, mixed, Deleted|DeletionNotConfirmed> *\/
 *     #[Effects]
 *     public function __invoke(Matches $matches): \Generator
 *
 * The run drives it, answering each effect, and what it returns is what it gives (a value or a
 * domain error). Without the mark a generator is a value, as a lazy list for `each` is; a
 * generator that yields effects and is not marked never runs, and the library says so where it
 * shows (a hint on the BrokenPipe). PHPStan, with the library's extension, reads the same mark.
 */
#[Attribute(Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final readonly class Effects
{
}
