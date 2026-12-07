<?php

declare(strict_types=1);

namespace Pipeline\Tests\Fixtures\DeclaredThrows;

use Pipeline\BrokenPipe;
use Pipeline\Pipeline;

use function PHPStan\Testing\assertType;

final class Text { public function __construct(public string $value) {} }

/** An attribute the configuration does not list: not a promise. */
#[\Attribute]
final class Quiet {}

final class Declared
{
    /** @throws void */
    public function __invoke(Text $t): string { return $t->value; }
}

// @throws void declares it as the attribute does: on a closure, an arrow function, an __invoke
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\DeclaredThrows\Text, string, *NEVER*>', Pipeline::for(Text::class)->pipe(/** @throws void */ static function (Text $t): string { return $t->value; }));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\DeclaredThrows\Text, string, *NEVER*>', Pipeline::for(Text::class)->pipe(/** @throws void */ static fn (Text $t): string => $t->value));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\DeclaredThrows\Text, string, *NEVER*>', Pipeline::for(Text::class)->pipe(new Declared()));
// a mention of it in prose is no promise, nor is an attribute the configuration does not list
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\DeclaredThrows\Text, string, Pipeline\BrokenPipe>', Pipeline::for(Text::class)->pipe(/** like `@throws void`, but said in passing */ static function (Text $t): string { return $t->value; }));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\DeclaredThrows\Text, string, Pipeline\BrokenPipe>', Pipeline::for(Text::class)->pipe(#[Quiet] static fn (Text $t): string => $t->value));
// a closure declaring nothing, even with nothing in it that throws: it promised nothing
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\DeclaredThrows\Text, string, Pipeline\BrokenPipe>', Pipeline::for(Text::class)->pipe(static fn (Text $t): string => $t->value));

// DeclaredThrows in any PHPDoc: a static method and a function asking about their callable
final class Attempt
{
    /**
     * @template T
     * @param callable(): T $work
     * @return T|DeclaredThrows<'work', BrokenPipe>
     */
    public static function run(callable $work): mixed { throw new \LogicException(); }
}

/**
 * @template T
 * @param callable(): T $work
 * @return T|DeclaredThrows<'work', BrokenPipe>
 */
function attempt(callable $work): mixed { throw new \LogicException(); }

assertType('1', Attempt::run(#[\Pipeline\NoThrow] static fn (): int => 1));
assertType('1|Pipeline\BrokenPipe', Attempt::run(static fn (): int => 1));
assertType('1', attempt(work: /** @throws void */ static fn (): int => 1));
assertType('1|Pipeline\BrokenPipe', attempt(static fn (): int => 1));
