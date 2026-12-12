<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Callables;

use ArrayIterator;
use Countable;
use Generator;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Stringable;
use Traversable;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Effects;
use Turnout\Pipeline\Internal\Callables;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Progress;

/** @implements Effect<bool> */
final readonly class Confirm implements Effect
{
}

final readonly class Word
{
    public function __construct(public string $value)
    {
    }
}

final readonly class Taken implements DomainError
{
}

final readonly class Down implements DomainError
{
}

interface Retryable
{
}

final readonly class Timeout implements DomainError, Retryable
{
}

final class Methods
{
    public static function shout(string $s): string
    {
        return strtoupper($s);
    }

    public function whisper(string $s): string
    {
        return strtolower($s);
    }

    public static function make(): self
    {
        return new self();
    }
}

/** A step whose name is empty: it gives none. */
final class Silent implements Stringable
{
    public function __invoke(Word $w): Word
    {
        return $w;
    }

    public function __toString(): string
    {
        return '';
    }
}

/** A step whose name cannot be had. */
final class Unnamable implements Stringable
{
    public function __invoke(Word $w): Word
    {
        return $w;
    }

    public function __toString(): string
    {
        throw new RuntimeException('no name');
    }
}

/** @template T */
final class GenericClass
{
    /**
     * @param T $in
     * @return list<T>
     */
    public function __invoke(mixed $in): array
    {
        return [$in];
    }
}

final class TemplateTwice
{
    /**
     * @template T
     * @phpstan-template T
     * @template U
     * @param T $in
     * @param U $also
     * @return T
     */
    public function __invoke(mixed $in, mixed $also = null): mixed
    {
        return $in;
    }
}

final class YieldsOnly
{
    /** @return Generator<Confirm> */
    #[Effects]
    public function __invoke(Word $w): Generator
    {
        yield new Confirm();
    }
}

final class YieldsByKey
{
    /** @return Generator<int, Confirm|Progress> */
    #[Effects]
    public function __invoke(Word $w): Generator
    {
        yield new Confirm();
    }
}

final class YieldsAndIsSent
{
    // three of the four types: read as written, though PHPStan wants all four
    /** @return Generator<int, Confirm, mixed> */ // @phpstan-ignore generics.lessTypes
    #[Effects]
    public function __invoke(Word $w): Generator
    {
        yield new Confirm();
    }
}

final class YieldsAndGives
{
    /** @return Generator<int, Confirm, mixed, Word> */
    #[Effects]
    public function __invoke(Word $w): Generator
    {
        yield new Confirm();

        return $w;
    }
}

final class NotMarked
{
    /** @return Generator<int, Confirm, mixed, Word> */
    public function __invoke(Word $w): Generator
    {
        yield new Confirm();

        return $w;
    }
}

final class Tagged
{
    /**
     * @param list<string> $other
     * @param list<int> $items
     * @return array<int>
     * @phpstan-return list<int>
     */
    public function __invoke(array $items, array $other = []): array
    {
        return $items;
    }
}

final class TaggedLate
{
    /**
     * @returns-note a tag that only starts like one
     * @return list<int>
     */
    public function __invoke(): array
    {
        return [];
    }
}

final class Backslashed
{
    /** @param Countable $items */
    public function __invoke(object $items): int
    {
        return 0;
    }
}

final class Shapes
{
    /**
     * @param callable(int, string):bool $check
     * @return array{a: int, b: string}
     */
    public function __invoke(callable $check): array
    {
        return ['a' => 1, 'b' => 'b'];
    }
}

final class Wrapped
{
    /**
     * @param list<int>
     *     |array{
     *         first: int,
     *         rest: list<int>,
     *     } $items
     * @return Countable
     *     &Traversable<
     *         string,
     *         int,
     *     >
     */
    public function __invoke(array $items): Countable&Traversable
    {
        return new ArrayIterator([]);
    }
}

final class OnOneLine
{
    /**
     * @param list<int>|array{first: int, rest: list<int>} $items
     * @return Countable&Traversable<string, int>
     */
    public function __invoke(array $items): Countable&Traversable
    {
        return new ArrayIterator([]);
    }
}

final class GenericGuard
{
    /**
     * @template T
     * @param T $in
     * @return T|Taken
     */
    public function __invoke(mixed $in): mixed
    {
        return $in;
    }
}

final class Fluent
{
    /** @return $this */
    public function __invoke(Word $w): self
    {
        return $this;
    }
}

abstract class BaseStep
{
}

final class ChildStep extends BaseStep
{
    public function __invoke(parent $from): static
    {
        return $this;
    }
}

final class Nullable
{
    /** @param ?Word $w */
    public function __invoke(?Word $w): ?Word
    {
        return $w;
    }
}

final class ByInterface
{
    /** @param Retryable $error */
    public function __invoke(Retryable $error): string
    {
        return 'retry';
    }
}

final class TakesAWord
{
    /** @return Pipeline<Word, Word, never> */
    public function __invoke(Word $w): Pipeline
    {
        return Pipeline::for(Word::class);
    }
}

final class GivesAUnion
{
    public function __invoke(): int|string
    {
        return random_int(0, 1) === 1 ? 1 : 'one';
    }
}

final class MakesOne
{
    /** @return Pipeline<Word, Word, never> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Word::class);
    }
}

/** What a step or handler is, read by reflection: names, types as written, where it is. */
final class CallablesTest extends TestCase
{
    public function testAStepIsLabelledByItsClassItsFunctionOrWhereItsClosureIs(): void
    {
        $line = __LINE__ + 1;
        $closure = static fn (string $s): string => $s;

        self::assertSame([
            "closure at CallablesTest.php:$line",
            'strtoupper',
            Methods::class . '::shout',
            Methods::class . '::whisper',
            Methods::class . '::shout',
            Silent::class,
            Silent::class,
        ], [
            Callables::label($closure),
            Callables::label('strtoupper'),
            Callables::label(Methods::shout(...)),
            Callables::label([new Methods(), 'whisper']),
            Callables::label(Methods::class . '::shout'),
            Callables::label(new Silent()),
            Callables::label(Silent::class),
        ]);
    }

    public function testAnObjectNamesItselfUnlessItsNameIsEmptyOrBroken(): void
    {
        self::assertSame([null, null], [Callables::name(new Silent()), Callables::name(new Unnamable())]);
        self::assertSame(
            [null, null],
            [Callables::name('strtoupper'), Callables::name(static fn (): string => 'x')],
            'a function, a closure',
        );
    }

    public function testAFunctionOrMethodNamedByAStringIsReadAsWritten(): void
    {
        self::assertSame(
            ['string', 'string'],
            [Callables::input('strtoupper'), Callables::input(Methods::class . '::shout')],
        );
        self::assertSame(
            Methods::class,
            Callables::output(Methods::class . '::make'),
            'a method by name: read as its class\'s, self its class',
        );
        self::assertSame([null, null], Callables::location('strtoupper'), 'a built-in function: no file');
        self::assertSame([null, null], Callables::madeAt(null));
    }

    public function testACallableTakingNothingTakesAnythingAndAHandlerSoEveryError(): void
    {
        $nothing = static fn (): string => 'x';

        self::assertSame('mixed', Callables::input($nothing));
        self::assertSame(DomainError::class, Callables::takes($nothing)->toString());
    }

    public function testAHandlerTakesTheClassesItsParameterNames(): void
    {
        self::assertSame([Taken::class . '|' . Down::class, Timeout::class . '&' . Retryable::class], [
            Callables::takes(static fn (Taken|Down $e): string => 'x')->toString(),
            Callables::takes(static fn (Timeout&Retryable $e): string => 'x')->toString(),
        ]);
    }

    public function testThePhpDocTypeIsReadAsWrittenItsShortNamesInFull(): void
    {
        self::assertSame(
            ['list<int>', 'list<int>'],
            [Callables::input(Tagged::class), Callables::output(Tagged::class)],
            'the parameter named, the PHPStan tag first',
        );
        self::assertSame(
            ['callable(int, string):bool', 'array{a: int, b: string}'],
            [Callables::input(Shapes::class), Callables::output(Shapes::class)],
            'spaces inside brackets',
        );
        self::assertSame(
            [Callables::input(OnOneLine::class), Callables::output(OnOneLine::class)],
            [Callables::input(Wrapped::class), Callables::output(Wrapped::class)],
            'a type wrapped over lines, inside brackets and before | and &, reads as written on one',
        );
        self::assertSame(
            ['list<int>|array{first: int, rest: list<int>}', 'Countable&Traversable<string, int>'],
            [Callables::input(Wrapped::class), Callables::output(Wrapped::class)],
            'each member of an intersection written with backslashes',
        );
        self::assertSame(
            'T|' . Taken::class,
            Callables::output(GenericGuard::class),
            'a class the native type does not name, by its full name; a template type as written',
        );
        self::assertSame(
            'list<' . Taken::class . '>',
            Callables::output(/** @return list<Taken> */ static fn (): array => []),
            'in a closure too, which PHP gives no namespace: the namespace of its file',
        );
        self::assertSame(Fluent::class, Callables::output(Fluent::class), '$this: the native type, self as its class');
        self::assertSame(
            [BaseStep::class, ChildStep::class],
            [Callables::input(ChildStep::class), Callables::output(ChildStep::class)],
            'parent and static as their classes',
        );
        self::assertSame('?' . Word::class, Callables::input(Nullable::class), 'nullable, kept so');
        self::assertSame(Retryable::class, Callables::input(ByInterface::class), 'an interface');
        self::assertSame(
            ['list<int>', 'Countable'],
            [Callables::output(TaggedLate::class), Callables::input(Backslashed::class)],
            'a tag only starting like @return; a class written with a backslash',
        );
    }

    public function testTheTemplatesOfTheMethodAndOfItsClassEachOnce(): void
    {
        self::assertSame(
            [['T'], ['T', 'U']],
            [Callables::templates(GenericClass::class), Callables::templates(TemplateTwice::class)],
        );
    }

    public function testAStepMarkedEffectsYieldsTheEffectsItsGeneratorNamesAndGivesWhatItReturns(): void
    {
        self::assertSame([
            [Confirm::class],
            [Confirm::class, Progress::class],
            [Confirm::class],
            [Confirm::class],
            [],
        ], [
            Callables::effects(YieldsOnly::class),
            Callables::effects(YieldsByKey::class),
            Callables::effects(YieldsAndIsSent::class),
            Callables::effects(YieldsAndGives::class),
            Callables::effects(NotMarked::class),
        ]);
        self::assertSame(
            ['mixed', Word::class],
            [Callables::output(YieldsAndIsSent::class), Callables::output(YieldsAndGives::class)],
        );
    }

    public function testOnlyAClassWhoseInvokeTakesNothingAndReturnsAPipelineMakesOne(): void
    {
        self::assertSame(
            [true, false, false],
            [
                Callables::makesAPipeline(MakesOne::class),
                Callables::makesAPipeline(TakesAWord::class),
                Callables::makesAPipeline(GivesAUnion::class),
            ],
        );
    }
}
