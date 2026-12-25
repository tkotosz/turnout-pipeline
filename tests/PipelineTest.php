<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use ArrayIterator;
use ArrayObject;
use Closure;
use ErrorException;
use Generator;
use InvalidArgumentException;
use IteratorAggregate;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Stringable;
use Throwable;
use Tkotosz\NoThrow\NoThrow;
use Tkotosz\Types\Type;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Observer;
use Turnout\Pipeline\ObservesRuns;
use Turnout\Pipeline\Pipeline;

final readonly class Text
{
    public function __construct(public string $value)
    {
    }
}

final readonly class TooShort implements DomainError
{
}

final readonly class TooLong implements DomainError
{
}

final readonly class Unreadable implements DomainError
{
}

/** What all/validateAll make their values into, by name. */
final readonly class Measured
{
    public function __construct(public int $length, public string $upper)
    {
    }
}

/** A class whose constructor refuses: made into, it is a BrokenPipe. */
final readonly class Refusing
{
    public function __construct(public int $length)
    {
        throw new RuntimeException("refused $length");
    }
}

interface Retryable
{
}

final readonly class TimedOut implements DomainError, Retryable
{
}

/** @implements IteratorAggregate<int, Text> */
final readonly class Texts implements IteratorAggregate
{
    /** @param list<Text> $texts */
    public function __construct(private array $texts)
    {
    }

    /** @return ArrayIterator<int, Text> */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->texts);
    }
}

final readonly class Pair
{
    public function __construct(public int $length, public string $upper)
    {
    }
}

/** The runtime: the two tracks, handlers, exceptions, the constructs, descriptions, the observer. */
/**
 * Makes a pipeline: given by its function's name.
 *
 * @return Pipeline<Text, int, BrokenPipe>
 */
function lengthOfText(): Pipeline
{
    return Pipeline::for(Text::class)->pipe(static fn (Text $t): int => strlen($t->value));
}

final class PipelineTest extends TestCase
{
    public function testAPipelineHeldAsAStepATeeOrAHandlerIsNotDescribedAsThrowingNothing(): void
    {
        $inner = Pipeline::for(Text::class)->pipe(#[NoThrow] static function (Text $t): Text {
            return $t;
        });
        $handler = Pipeline::for(TooShort::class)->pipe(static fn (TooShort $e): Text => new Text(''));
        $steps = Pipeline::for(Text::class)->pipe($inner)->tee($inner)->pipeError($handler)->describe()->steps;

        self::assertSame(
            [['pipeline', false], ['tee', false], ['handler', false]],
            array_map(static fn (StepDescription $s): array => [$s->kind, $s->noThrow], $steps),
        );
    }

    public function testANameGivenWinsOverTheNameAnObjectGivesItself(): void
    {
        $pipeline = static fn (?string $name): Pipeline => Pipeline::for(Text::class)
            ->tee(new Announce(), $name)
            ->pipe(static fn (Text $t): TooShort => new TooShort())
            ->pipeError(new Recover(), $name);
        $names = static fn (Pipeline $p): array => array_map(
            static fn (StepDescription $s): ?string => $s->name,
            $p->describe()->steps,
        );

        self::assertSame(['announce', null, 'recover'], $names($pipeline(null)));
        self::assertSame(['given', null, 'given'], $names($pipeline('given')));
    }

    public function testValidateEachIsNamedAfterItsPipelineAndTakesOnlyAnIterable(): void
    {
        $each = Pipeline::validateEach(
            Pipeline::for(Text::class, 'length')->pipe(static fn (Text $t): int => strlen($t->value)),
        );

        self::assertSame('validate each length', $each->describe()->name);
        // @phpstan-ignore argument.type (the mistake checked here)
        $broken = $each(new Text('a'));
        self::assertInstanceOf(BrokenPipe::class, $broken, 'not iterable');
        self::assertSame('validateEach: expected an iterable, got ' . Text::class, $broken->exception->getMessage());
    }

    public function testChooseTakesAFunctionMakingAPipelineAndChoicesByName(): void
    {
        $byFunction = Pipeline::choose(__NAMESPACE__ . '\\lengthOfText');
        self::assertSame(3, $byFunction(new Text('abc')));

        // PHPStan cannot infer the types of choices given by name
        // @phpstan-ignore argument.templateType, argument.templateType, argument.templateType
        $byName = Pipeline::choose(
            // @phpstan-ignore argument.type (so it takes them for mixed)
            first: Pipeline::for(Text::class)->pipe(static fn (Text $t): int => strlen($t->value)),
        );
        self::assertSame(2, $byName(new Text('ab')));
    }

    public function testValuesGoThroughTheStepsInOrder(): void
    {
        $pipeline = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): string => strtoupper($t->value))
            ->pipe(static fn (string $s): int => strlen($s));

        self::assertSame(5, $pipeline(new Text('hello')));
    }

    public function testAnErrorSkipsTheStepsAfterItUntilAHandlerTakesIt(): void
    {
        $steps = [];
        $pipeline = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): Text|TooShort => strlen($t->value) < 3 ? new TooShort() : $t)
            ->pipe(static function (Text $t) use (&$steps): string {
                $steps[] = 'upper';

                return strtoupper($t->value);
            })
            ->pipeError(static fn (TooLong $e): string => 'long')
            ->pipeError(static fn (TooShort $e): string => 'short');

        self::assertSame('short', $pipeline(new Text('hi')));
        self::assertSame([], $steps, 'the step after the error did not run');
        self::assertSame('HELLO', $pipeline(new Text('hello')));
    }

    public function testAHandlerTakesTheErrorsItsUnionNamesAndMayGiveAnotherError(): void
    {
        $short = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): TooShort|TooLong => strlen($t->value) < 3 ? new TooShort() : new TooLong())
            ->pipeError(static fn (TooShort|TooLong $e): TooLong => new TooLong());

        self::assertInstanceOf(TooLong::class, $short(new Text('a')));
    }

    public function testAHandlerTakesWhatItsParameterTypeNamesAnIntersectionToo(): void
    {
        $fail = static fn (DomainError $error): Pipeline => Pipeline::for(Text::class)->pipe(
            static fn (Text $t): DomainError => $error,
        );

        // an intersection: only errors of every one of its types; the others pass by
        $retry = $fail(new TimedOut())->pipeError(static fn (DomainError&Retryable $e): string => 'retried');
        self::assertSame('retried', $retry(new Text('x')));
        $other = $fail(new TooShort())->pipeError(static fn (DomainError&Retryable $e): string => 'retried');
        self::assertInstanceOf(TooShort::class, $other(new Text('x')), 'not retryable: passes by, no BrokenPipe');

        // a DNF type: an intersection in a union
        $dnf = static fn (DomainError $error): mixed => $fail($error)->pipeError(
            static fn ((DomainError&Retryable)|TooLong $e): string => 'handled',
        )(new Text('x'));
        self::assertSame(['handled', 'handled'], [$dnf(new TimedOut()), $dnf(new TooLong())]);
        self::assertInstanceOf(TooShort::class, $dnf(new TooShort()));

        // null or a scalar in a union is never an error; object takes any
        self::assertInstanceOf(
            TooShort::class,
            $fail(new TooShort())->pipeError(static fn (TooLong|string|null $e): string => 'long')(new Text('x')),
        );
        self::assertSame(
            'any',
            /* @phpstan-ignore argument.templateType (a handler PHPStan cannot tell the errors of: checked at run time
               here) */
            $fail(new TooShort())->pipeError(static fn (?object $e): string => 'any')(new Text('x')),
        );
    }

    public function testAPipelineCanBeAHandlerTakingTheErrorItStartsFrom(): void
    {
        $seen = [];
        $handler = Pipeline::for(TooShort::class, 'Answer too short')
            ->tee(static function (TooShort $e) use (&$seen): void {
                $seen[] = 'logged';
            })
            ->pipe(static fn (TooShort $e): string => 'short');
        $pipeline = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): Text|TooShort|TooLong => match (true) {
                strlen($t->value) < 3 => new TooShort(),
                strlen($t->value) > 5 => new TooLong(),
                default => $t,
            })
            ->pipeError($handler);

        self::assertSame('short', $pipeline(new Text('a')));
        self::assertSame(['logged'], $seen);
        self::assertInstanceOf(
            TooLong::class,
            $pipeline(new Text('too long')),
            'an error the pipeline does not start from passes by',
        );
        self::assertSame(['logged'], $seen);

        $handled = $pipeline->describe()->steps[1];
        self::assertSame(
            ['handler', 'Answer too short', TooShort::class],
            [$handled->kind, $handled->label, $handled->inputType],
        );
        self::assertSame(
            ['Answer too short'],
            array_map(
                static fn (PipelineDescription $held): string => $held->name,
                array_values($handled->holds),
            ),
        );
    }

    public function testAHandlerPipelineEndingWithTheErrorItTookKeepsItOnTheErrorTrack(): void
    {
        $seen = [];
        $logAndKeep = Pipeline::for(TooShort::class, 'Log and keep')
            ->tee(static function (TooShort $e) use (&$seen): void {
                $seen[] = 'logged';
            });
        $pipeline = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): Text|TooShort => strlen($t->value) < 3 ? new TooShort() : $t)
            ->pipeError($logAndKeep)
            ->pipe(static fn (Text $t): string => $t->value)
            ->pipeError(static fn (TooShort $e): string => 'too short');

        self::assertSame(
            'too short',
            $pipeline(new Text('a')),
            'the step after it is skipped; the next handler takes it',
        );
        self::assertSame(['logged'], $seen);
        self::assertSame('long enough', $pipeline(new Text('long enough')));
    }

    public function testAPipelineNestedAsAStepEndingWithADomainErrorGivesItOnTheErrorTrack(): void
    {
        $keep = Pipeline::for(TooShort::class, 'Keep')->tee(static function (TooShort $e): void {
        });
        $answer = Pipeline::for(TooShort::class, 'Answer')
            ->pipe($keep)
            ->pipe(static fn (TooShort $e): string => 'answered');

        self::assertInstanceOf(
            TooShort::class,
            $answer(new TooShort()),
            'what the nested pipeline ends with is sorted by type, as a step\'s result is',
        );

        // a construct used as a step is a nested pipeline too
        $chosen = Pipeline::for(TooShort::class, 'Answer')
            ->pipe(Pipeline::choose($keep))
            ->pipe(static fn (TooShort $e): string => 'answered');
        self::assertInstanceOf(TooShort::class, $chosen(new TooShort()));
    }

    public function testABrokenPipeCarriesTheNameTheStepWasGiven(): void
    {
        $broken = Pipeline::for(Text::class)->pipe(
            static fn (Text $t): string => throw new RuntimeException('no'),
            'Shout it',
        )(new Text('x'));

        self::assertInstanceOf(BrokenPipe::class, $broken);
        self::assertSame('Shout it', $broken->name);
        self::assertStringStartsWith('closure at PipelineTest.php:', $broken->step, 'where it is written stays');
    }

    public function testAnExceptionInAStepBecomesABrokenPipeNamingTheStep(): void
    {
        $pipeline = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): string => throw new RuntimeException('boom'));

        $result = $pipeline(new Text('x'));

        self::assertInstanceOf(BrokenPipe::class, $result);
        self::assertSame('boom', $result->exception->getMessage());
        self::assertStringStartsWith('closure at PipelineTest.php:', $result->step);
    }

    /**
     * @return iterable<string, array{
     *     Closure(Pipeline<Text, mixed, DomainError>): Pipeline<
     *         Text,
     *         mixed,
     *         DomainError
     *     >
     * }>
     */
    public static function nestings(): iterable
    {
        yield 'at the top' => [static fn (Pipeline $failing): Pipeline => $failing];
        yield 'in a nested pipeline' => [
            static fn (Pipeline $failing): Pipeline => Pipeline::for(Text::class)->pipe($failing),
        ];
        yield 'in a choice of a choose' => [
            static fn (Pipeline $failing): Pipeline => Pipeline::for(Text::class)->pipe(Pipeline::choose($failing)),
        ];
        yield 'in a part of an all' => [
            static function (Pipeline $failing): Pipeline {
                // a pipeline given untyped: the types a part needs, said
                /** @var Pipeline<Text, mixed, DomainError> $failing */
                return Pipeline::for(Text::class)->pipe(Pipeline::all(['part' => $failing]));
            },
        ];
        yield 'in a part of a validateAll' => [
            static function (Pipeline $failing): Pipeline {
                // a pipeline given untyped: the types a part needs, said
                /** @var Pipeline<Text, mixed, DomainError> $failing */
                return Pipeline::for(Text::class)->pipe(Pipeline::validateAll(['part' => $failing]));
            },
        ];
        yield 'in an item of an each' => [
            static fn (Pipeline $failing): Pipeline => Pipeline::for(Text::class)
                ->pipe(static fn (Text $t): array => [$t])
                ->pipe(Pipeline::each($failing)),
        ];
        yield 'in an item of a validateEach' => [
            static fn (Pipeline $failing): Pipeline => Pipeline::for(Text::class)
                ->pipe(static fn (Text $t): array => [$t])
                ->pipe(Pipeline::validateEach($failing)),
        ];
    }

    /**
     * @param Closure(Pipeline<Text, mixed, DomainError>): Pipeline<
     *     Text,
     *     mixed,
     *     DomainError
     * > $nest
     */
    #[DataProvider('nestings')]
    public function testAnExceptionInAHandlerBecomesABrokenPipeHoweverDeepItIs(Closure $nest): void
    {
        $exception = new LogicException('handling failed');
        $failing = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): TooShort => new TooShort())
            ->pipeError(static fn (TooShort $e): string => throw $exception);
        $pipeline = $nest($failing)->pipeError(
            static fn (BrokenPipe $e): string => $e->exception === $exception
                ? 'the BrokenPipe handler got it'
                : 'another BrokenPipe',
        );

        self::assertSame('the BrokenPipe handler got it', $pipeline(new Text('x')));
    }

    /**
     * @param Closure(Pipeline<Text, mixed, DomainError>): Pipeline<
     *     Text,
     *     mixed,
     *     DomainError
     * > $nest
     */
    #[DataProvider('nestings')]
    public function testAHandlerMarkedNoThrowThatThrowsStopsTheRunHoweverDeepItIs(Closure $nest): void
    {
        $exception = new LogicException('the claim was wrong');
        $failing = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): TooShort => new TooShort())
            // a wrong claim, on purpose: the library's PHPStan rule reports it, the runtime must not hide it
            // @phpstan-ignore noThrow.arrowFunction
            ->pipeError(#[NoThrow] static fn (TooShort $e): string => throw $exception);
        // a BrokenPipe handler around it does not get it: the exception leaves the run as it was
        $pipeline = $nest($failing)->pipeError(static fn (BrokenPipe $e): string => 'turned into a BrokenPipe');

        try {
            $pipeline(new Text('x'));
            self::fail('the exception was not thrown');
        } catch (LogicException $thrown) {
            self::assertSame($exception, $thrown);
        }
    }

    public function testAStepMarkedNoThrowThatThrowsStopsTheRun(): void
    {
        $exception = new RuntimeException('the claim was wrong');
        $marked = Pipeline::for(Text::class)
            // a wrong claim, on purpose: the library's PHPStan rule reports it, the runtime must not hide it
            // @phpstan-ignore noThrow.arrowFunction
            ->pipe(Pipeline::for(Text::class)->pipe(#[NoThrow] static fn (Text $t): string => throw $exception))
            ->pipeError(static fn (BrokenPipe $e): string => 'turned into a BrokenPipe');
        $unmarked = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): string => throw $exception)
            ->pipeError(static fn (BrokenPipe $e): string => 'turned into a BrokenPipe');

        self::assertSame('turned into a BrokenPipe', $unmarked(new Text('x')));
        $this->expectExceptionObject($exception);
        $marked(new Text('x'));
    }

    public function testAStepDeclaringThrowsVoidThatThrowsStopsTheRun(): void
    {
        // @throws void declares it as #[NoThrow] does: the types add no BrokenPipe, so the runtime may not make one
        $exception = new RuntimeException('the claim was wrong');
        $declared = Pipeline::for(Text::class)
            // a wrong claim, on purpose: the library's PHPStan rule reports it, the runtime must not hide it
            // @phpstan-ignore noThrow.arrowFunction
            ->pipe(/** @throws void */ static fn (Text $t): string => throw $exception)
            ->pipeError(static fn (DomainError $e): string => 'turned into an error');

        $this->expectExceptionObject($exception);
        $declared(new Text('x'));
    }

    public function testNoThrowIsReadFromTheClassItsInvokeOrTheClosure(): void
    {
        $steps = Pipeline::for(Text::class)
            ->pipe(new MarkedClass())
            ->pipe(new MarkedInvoke())
            ->pipe(#[NoThrow] static fn (Text $t): Text => $t)
            ->pipe(static fn (Text $t): Text => $t)
            ->tee(#[NoThrow] static function (Text $t): void {
            })
            ->pipeError(#[NoThrow] static fn (TooShort $e): string => 'short')
            ->describe()->steps;

        self::assertSame(
            [true, true, true, false, true, true],
            array_map(static fn (StepDescription $step): bool => $step->noThrow, $steps),
        );
    }

    public function testChooseTakesTheFirstPipelineThatAcceptsTheInput(): void
    {
        $short = Pipeline::for(Text::class, 'short')
            ->pipe(static fn (Text $t): Text|NotAccepted => strlen($t->value) <= 3 ? $t : new NotAccepted())
            ->pipe(static fn (Text $t): string => 'short');
        $long = Pipeline::for(Text::class, 'long')
            ->pipe(static fn (Text $t): Text|NotAccepted => strlen($t->value) > 3 ? $t : new NotAccepted())
            ->pipe(static fn (Text $t): string => 'long');
        $empty = Pipeline::for(Text::class, 'none')->pipe(static fn (Text $t): NotAccepted => new NotAccepted());
        $choose = Pipeline::choose($short, $long);

        self::assertSame(['short', 'long'], [$choose(new Text('abc')), $choose(new Text('abcd'))]);
        self::assertInstanceOf(NoneAccepted::class, Pipeline::choose($empty)(new Text('x')));
    }

    public function testNoneAcceptedKeepsWhatEachChoiceGaveAndWhy(): void
    {
        $why = new ArrayObject(['too short']);
        $first = Pipeline::for(Text::class, 'first')->pipe(
            static fn (Text $t): NotAccepted => new NotAccepted('not the first'),
        );
        $second = Pipeline::for(Text::class, 'second')->pipe(
            static fn (Text $t): NotAccepted => new NotAccepted('not the second', $why),
        );

        self::assertEquals(
            new NoneAccepted([new NotAccepted('not the first'), new NotAccepted('not the second', $why)]),
            Pipeline::choose($first, $second)(new Text('x')),
        );
    }

    public function testChooseEachAndValidateEachTakeWhatMakesAPipeline(): void
    {
        $long = Pipeline::for(Text::class, 'long')
            ->pipe(static fn (Text $t): Text|NotAccepted => strlen($t->value) > 3 ? $t : new NotAccepted())
            ->pipe(static fn (Text $t): string => 'long');
        $choose = Pipeline::choose(
            new ShortText(),
            $long,
            static fn () => Pipeline::for(Text::class, 'any')->pipe(static fn (Text $t): string => 'any'),
        );

        self::assertSame(['short', 'long'], [$choose(new Text('abc')), $choose(new Text('abcd'))]);
        self::assertSame(
            ['short', 'long', 'any'],
            array_map(
                static fn (PipelineDescription $choice): string => $choice->name,
                array_values($choose->describe()->steps[0]->holds),
            ),
            'each choice as the pipeline it made',
        );
        self::assertSame([3, 1], Pipeline::each(new LengthOf())([new Text('abc'), new Text('a')]));
        self::assertEquals(
            new Invalid([1 => new TooShort()]),
            Pipeline::validateEach(new LengthOf())([new Text('a'), new Text('')]),
        );
    }

    public function testWhatMakesSomethingElseThanAPipelineIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('choose: Closure makes string, not a pipeline');

        /* @phpstan-ignore argument.type, argument.templateType, argument.templateType, argument.templateType (the
           mistake checked here: no pipeline in it) */
        Pipeline::choose(static fn (): string => 'not a pipeline');
    }

    public function testEachGivesTheValuesOrTheFirstError(): void
    {
        $length = Pipeline::for(Text::class)->pipe(
            static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value),
        );
        $each = Pipeline::each($length);

        self::assertSame([1, 2], $each([new Text('a'), new Text('bb')]));
        self::assertInstanceOf(TooShort::class, $each([new Text('a'), new Text(''), new Text('ccc')]));
    }

    public function testEachTakesAnyIterableAndGivesAList(): void
    {
        $length = Pipeline::for(Text::class)->pipe(static fn (Text $t): int => strlen($t->value));
        $each = Pipeline::each($length);
        $generator = (static function (): Generator {
            yield 'x' => new Text('a');
            yield 'x' => new Text('bb');
        })();

        self::assertSame([1, 2], $each(new Texts([new Text('a'), new Text('bb')])), 'a collection');
        self::assertSame([1, 2], $each($generator), 'a generator, its keys repeated');
        self::assertSame(
            [1, 2],
            $each(['ada' => new Text('a'), 'bob' => new Text('bb')]),
            'an array keyed by name: a list out',
        );
        // @phpstan-ignore argument.type (the mistake checked here)
        $broken = $each(new Text('a'));
        self::assertInstanceOf(BrokenPipe::class, $broken, 'not iterable');
        self::assertSame('each: expected an iterable, got ' . Text::class, $broken->exception->getMessage());
    }

    public function testAllGivesThePartsValuesByName(): void
    {
        $length = Pipeline::for(Text::class)->pipe(
            static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value),
        );
        $upper = Pipeline::for(Text::class)->pipe(new Upper());
        $all = Pipeline::all(['length' => $length, 'upper' => $upper]);

        self::assertSame(['length' => 2, 'upper' => 'HI'], $all(new Text('hi')));
        self::assertInstanceOf(TooShort::class, $all(new Text('')), 'the first part that fails gives its error');
    }

    public function testAllMakesThePartsValuesIntoAnObjectByName(): void
    {
        $length = Pipeline::for(Text::class)->pipe(
            static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value),
        );
        $upper = Pipeline::for(Text::class)->pipe(new Upper());
        $all = Pipeline::all(['upper' => $upper, 'length' => $length], into: Measured::class);

        self::assertEquals(new Measured(2, 'HI'), $all(new Text('hi')), 'by name, whatever the order');
        self::assertInstanceOf(TooShort::class, $all(new Text('')), 'a part failing: its error, no object');
        self::assertSame(Measured::class, $all->describe()->steps[0]->outputType);
    }

    public function testValidateAllMakesItsValuesIntoAnObjectWhenEveryPartPasses(): void
    {
        $length = Pipeline::for(Text::class)->pipe(
            static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value),
        );
        $upper = Pipeline::for(Text::class)->pipe(
            static fn (Text $t): string|TooLong => strlen($t->value) > 3 ? new TooLong() : strtoupper($t->value),
        );
        $validate = Pipeline::validateAll(['length' => $length, 'upper' => $upper], into: Measured::class);

        self::assertEquals(new Measured(2, 'HI'), $validate(new Text('hi')));
        self::assertEquals(new Invalid(['length' => new TooShort()]), $validate(new Text('')));
        self::assertEquals(new Invalid(['upper' => new TooLong()]), $validate(new Text('toolong')));
    }

    public function testAConstructorThatThrowsIsABrokenPipe(): void
    {
        $length = Pipeline::for(Text::class)->pipe(static fn (Text $t): int => strlen($t->value));

        $made = [
            Pipeline::all(['length' => $length], into: Refusing::class),
            Pipeline::validateAll(['length' => $length], into: Refusing::class),
        ];
        foreach ($made as $pipeline) {
            $broken = $pipeline(new Text('hi'));

            self::assertInstanceOf(BrokenPipe::class, $broken);
            self::assertSame('refused 2', $broken->exception->getMessage());
        }
    }

    public function testIntoAClassThereIsNotIsRefusedWhenThePipelineIsBuilt(): void
    {
        $this->expectExceptionObject(
            new InvalidArgumentException('validateAll(into: Nowhere\\Measured): no such class'),
        );

        // @phpstan-ignore argument.type (the class not there on purpose)
        Pipeline::validateAll(['length' => Pipeline::for(Text::class)], into: 'Nowhere\\Measured');
    }

    public function testThePartsOfAllAreNamed(): void
    {
        $part = Pipeline::for(Text::class);
        $wrongs = [
            // @phpstan-ignore argument.type, argument.templateType (unnamed on purpose: refused at runtime too)
            static fn (): Pipeline => Pipeline::all([$part]),
            // @phpstan-ignore argument.type, argument.templateType (one unnamed)
            static fn (): Pipeline => Pipeline::validateAll([$part, 'named' => $part]),
            // @phpstan-ignore argument.type, argument.templateType (none)
            static fn (): Pipeline => Pipeline::all([]),
        ];
        foreach ($wrongs as $wrong) {
            try {
                $wrong();
                self::fail('a part without a name, or no part, is refused');
            } catch (InvalidArgumentException $e) {
                self::assertMatchesRegularExpression(
                    '/^(all|validateAll): (give the parts by name|give at least one part)/',
                    $e->getMessage(),
                );
            }
        }
    }

    public function testTeeRunsAnActionAndPassesTheValueOn(): void
    {
        $seen = [];
        $pipeline = Pipeline::for(Text::class)
            ->tee(static function (Text $t) use (&$seen): void {
                $seen[] = $t->value;
            })
            ->pipe(static fn (Text $t): string => strtoupper($t->value));

        self::assertSame('HI', $pipeline(new Text('hi')));
        self::assertSame(['hi'], $seen);
    }

    public function testATeeThatFailsPutsItsErrorOnTheErrorTrack(): void
    {
        $returns = Pipeline::for(Text::class)->tee(
            static fn (Text $t): ?TooShort => $t->value === '' ? new TooShort() : null,
        );
        $throws = Pipeline::for(Text::class)->tee(
            static fn (Text $t): never => throw new RuntimeException('mail down'),
        );

        self::assertInstanceOf(TooShort::class, $returns(new Text('')));
        self::assertEquals(new Text('x'), $returns(new Text('x')));
        self::assertInstanceOf(BrokenPipe::class, $throws(new Text('x')));
    }

    public function testRunNeverTellsAnObserverOfRunsAboutTheRunAsAWhole(): void
    {
        $observer = new class implements ObservesRuns {
            /** @var list<string> */
            public array $seen = [];

            public function runStarted(string $name, ?string $runId): void
            {
                $this->seen[] = "run $name";
            }

            public function started(StepDescription $step, mixed $input): void
            {
                $this->seen[] = "start $step->kind";
            }

            public function gave(StepDescription $step, mixed $output): void
            {
                $this->seen[] = "gave $step->kind";
            }

            public function failed(StepDescription $step, Throwable $exception): void
            {
                $this->seen[] = "failed $step->kind";
            }

            public function runEnded(string $outcome, bool $kept): void
            {
                $this->seen[] = "ended $outcome";
            }
        };
        $pipeline = Pipeline::for(Text::class, 'Shout')
            ->pipe(static fn (Text $t): string => $t->value === ''
                ? throw new RuntimeException('empty')
                : strtoupper($t->value));

        // whatever runs the pipeline tells it about the run: run() only about the stages, even when
        // the run ends broken
        self::assertSame('HI', $pipeline->run(new Text('hi'), $observer));
        self::assertInstanceOf(BrokenPipe::class, $pipeline->run(new Text(''), $observer));
        self::assertSame(['start step', 'gave step', 'start step', 'failed step'], $observer->seen);
    }

    public function testAPipelineAsATeeIsNestedLikeAStep(): void
    {
        $observer = new class implements Observer {
            /** @var list<string> */
            public array $seen = [];

            public function started(StepDescription $step, mixed $input): void
            {
                $this->seen[] = 'start ' . ($step->name ?? $step->kind);
            }

            public function gave(StepDescription $step, mixed $output): void
            {
                $this->seen[] = 'gave ' . ($step->name ?? $step->kind);
            }

            public function failed(StepDescription $step, Throwable $exception): void
            {
                $this->seen[] = 'failed ' . ($step->name ?? $step->kind);
            }
        };
        $notify = Pipeline::for(Text::class, 'Notify')
            ->pipe(
                static fn (Text $t): string|TooShort => $t->value === '' ? new TooShort() : "mail: $t->value",
                'Write a mail',
            )
            ->pipe(
                static fn (string $mail): string => $mail === 'mail: down'
                    ? throw new RuntimeException('mail down')
                    : 'sent',
                'Send it',
            );
        $pipeline = Pipeline::for(Text::class)
            ->tee($notify)
            ->pipe(static fn (Text $t): string => strtoupper($t->value));

        // the value goes on unchanged; the pipeline's steps are observed inside the tee
        self::assertSame('HI', $pipeline->run(new Text('hi'), $observer));
        self::assertSame(
            [
                'start tee',
                'start Write a mail',
                'gave Write a mail',
                'start Send it',
                'gave Send it',
                'gave tee',
                'start step',
                'gave step',
            ],
            $observer->seen,
        );
        // what it ends with on its error track goes on the error track; an exception is a BrokenPipe
        self::assertInstanceOf(TooShort::class, $pipeline(new Text('')));
        $broken = $pipeline(new Text('down'));
        self::assertInstanceOf(BrokenPipe::class, $broken);
        self::assertSame('Send it', $broken->name);

        $tee = $pipeline->describe()->steps[0];
        self::assertSame(['tee', 'Notify', Text::class], [$tee->kind, $tee->label, $tee->inputType]);
        self::assertSame(
            ['Notify'],
            array_map(
                static fn (PipelineDescription $held): string => $held->name,
                array_values($tee->holds),
            ),
        );
    }

    public function testValidateAllRunsEveryPartAndGivesEveryError(): void
    {
        $ran = [];
        $notEmpty = Pipeline::for(Text::class)->pipe(static function (Text $t) use (&$ran): string|TooShort {
            $ran[] = 'not empty';

            return $t->value === '' ? new TooShort() : $t->value;
        });
        $short = Pipeline::for(Text::class)->pipe(static function (Text $t) use (&$ran): int|TooLong {
            $ran[] = 'short';

            return strlen($t->value) > 3 ? new TooLong() : strlen($t->value);
        });
        $validate = Pipeline::validateAll(['text' => $notEmpty, 'length' => $short]);

        self::assertSame(['text' => 'hi', 'length' => 2], $validate(new Text('hi')));
        $invalid = $validate(new Text('toolong'));
        self::assertInstanceOf(Invalid::class, $invalid);
        self::assertEquals(['length' => new TooLong()], $invalid->errors, 'by the name of the part');
        $ran = [];
        $empty = Pipeline::for(Text::class)->pipe(static fn (Text $t): TooShort => new TooShort());
        $both = Pipeline::validateAll(['text' => $empty, 'length' => $short]);
        self::assertEquals(
            new Invalid(['text' => new TooShort()]),
            $both(new Text('x')),
            'the second part worked: only the first error',
        );
        self::assertSame(['short'], $ran, 'every part ran');
    }

    public function testValidateEachRunsEveryItemAndGivesEveryErrorByItem(): void
    {
        $length = Pipeline::for(Text::class)->pipe(
            static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value),
        );
        $validate = Pipeline::validateEach($length);

        self::assertSame([1, 2], $validate([new Text('a'), new Text('bb')]));
        self::assertEquals(
            new Invalid([1 => new TooShort(), 3 => new TooShort()]),
            $validate([new Text('a'), new Text(''), new Text('c'), new Text('')]),
        );
    }

    public function testValidateEachKeysTheErrorsByPositionWhateverTheIterable(): void
    {
        $length = Pipeline::for(Text::class)->pipe(
            static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value),
        );
        $validate = Pipeline::validateEach($length);

        self::assertSame([1, 2], $validate(new Texts([new Text('a'), new Text('bb')])));
        self::assertEquals(
            new Invalid([1 => new TooShort()]),
            $validate(['ada' => new Text('a'), 'bob' => new Text('')]),
            'by position, not by name',
        );
        self::assertEquals(new Invalid([0 => new TooShort()]), $validate((static function (): Generator {
            yield new Text('');
            yield new Text('a');
        })()));
        // @phpstan-ignore argument.type (the mistake checked here)
        self::assertInstanceOf(BrokenPipe::class, $validate(new Text('a')), 'not iterable');
    }

    public function testABrokenPipeIsNotAValidationProblem(): void
    {
        $breaks = Pipeline::for(Text::class)->pipe(static fn (Text $t): int => throw new RuntimeException('db down'));
        $short = Pipeline::for(Text::class)->pipe(static fn (Text $t): TooShort => new TooShort());

        self::assertInstanceOf(
            BrokenPipe::class,
            Pipeline::validateAll(['short' => $short, 'breaks' => $breaks])(new Text('x')),
        );
        self::assertInstanceOf(BrokenPipe::class, Pipeline::validateEach($breaks)([new Text('x')]));
    }

    public function testConstructsNestAsSteps(): void
    {
        $length = Pipeline::for(Text::class)->pipe(static fn (Text $t): int => strlen($t->value));
        $pipeline = Pipeline::for(Text::class)
            ->pipe(Pipeline::all([
                'length' => $length,
                'upper' => Pipeline::for(Text::class)->pipe(static fn (Text $t): string => strtoupper($t->value)),
            ]))
            ->pipe(static fn (array $p): Pair => new Pair(...$p))
            ->pipe(static fn (Pair $p): string => "$p->upper:$p->length");

        self::assertSame('HI:2', $pipeline(new Text('hi')));
    }

    public function testAPipelineCanTakeAnyTypeOfValue(): void
    {
        $check = Pipeline::for(Type::string(), 'Check a word')
            ->pipe(static fn (string $word): string|TooShort => strlen($word) < 3 ? new TooShort() : $word)
            ->pipe(static fn (string $word): int => strlen($word));
        $count = Pipeline::for(Type::listOf(Text::class))->pipe(static fn (array $texts): int => count($texts));

        self::assertSame(5, $check('hello'));
        self::assertInstanceOf(TooShort::class, $check('hi'));
        self::assertSame([3, 4], Pipeline::each($check)(['one', 'four']));
        self::assertSame(2, $count([new Text('a'), new Text('b')]));
    }

    public function testAHandlerPipelineTakesTheErrorsItsInputMatches(): void
    {
        $answer = Pipeline::for(Type::anyOf(TooShort::class, TooLong::class), 'Answer a bad length')
            ->pipe(static fn (TooShort|TooLong $e): string => $e instanceof TooShort ? 'too short' : 'too long');
        $check = static fn (string $error): Pipeline => Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): Text|TooShort|TooLong|Unreadable => match ($error) {
                'short' => new TooShort(),
                'long' => new TooLong(),
                'unreadable' => new Unreadable(),
                default => $t,
            })
            ->pipe(static fn (Text $t): string => $t->value)
            ->pipeError($answer);

        self::assertSame('too short', $check('short')(new Text('x')));
        self::assertSame('too long', $check('long')(new Text('x')));
        self::assertInstanceOf(
            Unreadable::class,
            $check('unreadable')(new Text('x')),
            'an error it does not match passes by',
        );
        self::assertSame('x', $check('none')(new Text('x')));
    }

    public function testPipelineHasOnlyItsDocumentedPublicMethods(): void
    {
        $methods = array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            new ReflectionClass(Pipeline::class)->getMethods(ReflectionMethod::IS_PUBLIC),
        );
        sort($methods);

        // what the internals need is in Internal\Stages, not on Pipeline
        self::assertSame(
            [
                '__invoke',
                'all',
                'answering',
                'choose',
                'describe',
                'each',
                'for',
                'named',
                'pipe',
                'pipeError',
                'resolve',
                'run',
                'tee',
                'unresolved',
                'validateAll',
                'validateEach',
            ],
            $methods,
        );
    }

    public function testAPipelineDescribesTheTypeItTakes(): void
    {
        $describe = static fn (Pipeline $pipeline): array => [
            $pipeline->describe()->name,
            $pipeline->describe()->inputType,
        ];

        self::assertSame(['string', 'string'], $describe(Pipeline::for(Type::string())));
        self::assertSame(
            ['list<Text>', 'list<' . Text::class . '>'],
            $describe(Pipeline::for(Type::listOf(Text::class))),
            'named by the type with short class names',
        );
        self::assertSame(
            ['Answer', TooShort::class . '|' . TooLong::class],
            $describe(Pipeline::for(Type::anyOf(TooShort::class, TooLong::class), 'Answer')),
        );
        self::assertSame(['Text', Text::class], $describe(Pipeline::for(Text::class)));
        self::assertSame(
            ['each Text', 'iterable<' . Text::class . '>'],
            $describe(Pipeline::each(Pipeline::for(Text::class))),
        );
    }

    public function testAClassThatDoesNotExistIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // @phpstan-ignore argument.type (the mistake checked here)
        Pipeline::for('App\\Nope');
    }

    public function testANamedPipelineIsTheSamePipelineUnderAnotherName(): void
    {
        $pipeline = Pipeline::for(Text::class, 'Before')->pipe(static fn (Text $t): int => strlen($t->value));
        $named = $pipeline->named('After');

        self::assertSame(['Before', 'After'], [$pipeline->describe()->name, $named->describe()->name]);
        self::assertSame(2, $named(new Text('hi')));
    }

    public function testAPipelineDescribesItself(): void
    {
        $inner = Pipeline::for(Text::class, 'Inner')->pipe(new Upper());
        $pipeline = Pipeline::for(Text::class, 'Outer')
            ->pipe($inner)
            ->pipe(static fn (string $s): int => strlen($s))
            ->pipeError(static fn (TooShort $e): int => 0);

        $description = $pipeline->describe();

        self::assertSame(['Outer', Text::class], [$description->name, $description->inputType]);
        self::assertSame(
            ['pipeline', 'step', 'handler'],
            array_map(static fn (StepDescription $s): string => $s->kind, $description->steps),
        );
        self::assertSame(
            [Upper::class, Text::class, 'string'],
            [
                $description->steps[0]->holds[0]->steps[0]->label,
                $description->steps[0]->holds[0]->steps[0]->inputType,
                $description->steps[0]->holds[0]->steps[0]->outputType,
            ],
        );
        self::assertSame(['string', 'int'], [$description->steps[1]->inputType, $description->steps[1]->outputType]);
        self::assertSame(TooShort::class, $description->steps[2]->inputType);
    }

    public function testAStepCanBeGivenANameForPeopleToRead(): void
    {
        $steps = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): Text|TooShort => strlen($t->value) < 2 ? new TooShort() : $t, 'Take the text')
            ->tee(static function (Text $t): void {
            }, 'Look at it')
            ->pipe(Pipeline::all(['text' => Pipeline::for(Text::class)]), 'Keep it')
            ->pipeError(static fn (TooShort $e): array => ['text' => new Text('short')], 'Answer short')
            ->pipe(static fn (array $values): Text => $values['text'])
            ->describe()->steps;

        self::assertSame(
            ['Take the text', 'Look at it', 'Keep it', 'Answer short', null],
            array_map(static fn (StepDescription $step): ?string => $step->name, $steps),
        );
        self::assertStringStartsWith('closure at', $steps[0]->label, 'where it is written stays');
    }

    public function testADescriptionReadsTypesWrittenInPHPDoc(): void
    {
        $steps = Pipeline::for(Text::class)
            ->pipe(new Words())
            ->pipe(/** @param list<string> $words */ static fn (array $words): int => count($words))
            ->pipe(
                /** @return array<string, int|float>|TooLong */
                static fn (int $count): array|TooLong => $count > 9 ? new TooLong() : ['count' => $count],
            )
            ->pipeError(new CountInvalid())
            ->describe()->steps;

        self::assertSame(['list<string>', 'int'], [$steps[0]->outputType, $steps[1]->outputType]);
        self::assertSame('list<string>', $steps[1]->inputType, 'a closure\'s @param');
        self::assertSame(
            'array<string, int|float>|' . TooLong::class,
            $steps[2]->outputType,
            'a class in PHPDoc gets its full name',
        );
        self::assertSame(Invalid::class . '<TooShort>', $steps[3]->inputType, 'a handler\'s @param');
    }

    public function testTheObserverIsToldAboutEveryStepNestedOnesToo(): void
    {
        $observer = new class implements Observer {
            /** @var list<string> */
            public array $seen = [];

            public function started(StepDescription $step, mixed $input): void
            {
                $this->seen[] = "start $step->kind";
            }

            public function gave(StepDescription $step, mixed $output): void
            {
                $this->seen[] = "gave $step->kind";
            }

            public function failed(StepDescription $step, Throwable $exception): void
            {
                $this->seen[] = "failed $step->kind";
            }
        };
        $pipeline = Pipeline::for(Text::class)
            ->pipe(Pipeline::for(Text::class)->pipe(new Upper()))
            ->pipe(static fn (string $s): int => throw new RuntimeException('no'))
            ->pipeError(static fn (BrokenPipe $e): int => -1);

        self::assertSame(-1, $pipeline->run(new Text('a'), $observer));
        self::assertSame(
            [
                'start pipeline',
                'start step',
                'gave step',
                'gave pipeline',
                'start step',
                'failed step',
                'start handler',
                'gave handler',
            ],
            $observer->seen,
        );
    }

    public function testTheObserverSeesAWrongNoThrowClaimAtTheCallableAndOnTheWayOut(): void
    {
        $observer = new class implements Observer {
            /** @var list<string> */
            public array $seen = [];

            public function started(StepDescription $step, mixed $input): void
            {
            }

            public function gave(StepDescription $step, mixed $output): void
            {
            }

            public function failed(StepDescription $step, Throwable $exception): void
            {
                $this->seen[] = "failed $step->kind: {$exception->getMessage()}";
            }
        };
        $exception = new LogicException('handling failed');
        $pipeline = Pipeline::for(Text::class)->pipe(Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): TooShort => new TooShort())
            // @phpstan-ignore noThrow.arrowFunction (a wrong claim, on purpose)
            ->pipeError(#[NoThrow] static fn (TooShort $e): string => throw $exception));

        try {
            $pipeline->run(new Text('x'), $observer);
        } catch (LogicException) {
        }
        self::assertSame(['failed handler: handling failed', 'failed pipeline: handling failed'], $observer->seen);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function observerFailures(): iterable
    {
        foreach (['started', 'gave', 'failed'] as $when) {
            yield "in $when, at a step of the pipeline" => [$when, false];
            yield "in $when, at a step of a nested pipeline" => [$when, true];
        }
    }

    #[DataProvider('observerFailures')]
    public function testAnObserverThatThrowsNeverChangesTheRun(string $when, bool $nested): void
    {
        // the observer throws when told $when about ThrowsOnEmpty (which throws itself on an empty text)
        $observer = new class ($when) implements Observer {
            public int $told = 0;

            public ?int $toldWhenItBroke = null;

            public function __construct(private readonly string $when)
            {
            }

            public function started(StepDescription $step, mixed $input): void
            {
                $this->tell('started', $step);
            }

            public function gave(StepDescription $step, mixed $output): void
            {
                $this->tell('gave', $step);
            }

            public function failed(StepDescription $step, Throwable $exception): void
            {
                $this->tell('failed', $step);
            }

            private function tell(string $what, StepDescription $step): void
            {
                ++$this->told;
                if ($what === $this->when && $step->label === ThrowsOnEmpty::class) {
                    $this->toldWhenItBroke = $this->told;
                    throw new LogicException('the observer broke');
                }
            }
        };
        $step = new ThrowsOnEmpty();
        $pipeline = Pipeline::for(Text::class)
            ->pipe($nested ? Pipeline::for(Text::class)->pipe($step) : $step)
            ->pipe(static fn (string $s): int => strlen($s));

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);
        try {
            $result = $pipeline->run(new Text($when === 'failed' ? '' : 'abc'), $observer);
        } finally {
            restore_error_handler();
        }

        if ($when === 'failed') {
            self::assertInstanceOf(BrokenPipe::class, $result, "the step's own exception is still a BrokenPipe");
            self::assertSame(ThrowsOnEmpty::class, $result->step, 'naming the step that threw');
        } else {
            self::assertSame(3, $result, 'the run gives what it gives unobserved');
        }
        self::assertSame(
            [
                'The pipeline observer ' . get_debug_type($observer)
                . ' threw LogicException (the observer broke); it is told nothing more of this run',
            ],
            $warnings,
        );
        self::assertSame($observer->toldWhenItBroke, $observer->told, 'told nothing more of the run');
    }

    public function testAnObserverThatThrowsUnderAnErrorHandlerThatThrowsToo(): void
    {
        // frameworks turn warnings into exceptions: the run still goes on, the log has the message
        $observer = new class implements Observer {
            public function started(StepDescription $step, mixed $input): void
            {
                throw new LogicException('the observer broke');
            }

            public function gave(StepDescription $step, mixed $output): void
            {
            }

            public function failed(StepDescription $step, Throwable $exception): void
            {
            }
        };
        $log = (string) tempnam(sys_get_temp_dir(), 'pipeline-log-');
        $before = ini_set('error_log', $log);
        set_error_handler(
            static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level),
        );
        try {
            $result = Pipeline::for(Text::class)->pipe(new Upper())->run(new Text('abc'), $observer);
        } finally {
            restore_error_handler();
            ini_set('error_log', (string) $before);
        }

        self::assertSame('ABC', $result);
        self::assertStringContainsString('threw LogicException (the observer broke)', (string) file_get_contents($log));
        unlink($log);
    }
}

/** An action naming itself. */
final class Announce implements Stringable
{
    public function __invoke(Text $text): void
    {
    }

    public function __toString(): string
    {
        return 'announce';
    }
}

/** A handler naming itself. */
final class Recover implements Stringable
{
    public function __invoke(TooShort $error): Text
    {
        return new Text('recovered');
    }

    public function __toString(): string
    {
        return 'recover';
    }
}

final class ThrowsOnEmpty
{
    public function __invoke(Text $text): string
    {
        return $text->value === '' ? throw new RuntimeException('empty') : strtoupper($text->value);
    }
}

final class Upper
{
    public function __invoke(Text $text): string
    {
        return strtoupper($text->value);
    }
}

#[NoThrow]
final class MarkedClass
{
    public function __invoke(Text $text): Text
    {
        return $text;
    }
}

final class MarkedInvoke
{
    #[NoThrow]
    public function __invoke(Text $text): Text
    {
        return $text;
    }
}

final class Words
{
    /** @return list<string> */
    public function __invoke(Text $text): array
    {
        return array_values(array_filter(explode(' ', $text->value)));
    }
}

final class CountInvalid
{
    /** @param Invalid<TooShort> $invalid */
    public function __invoke(Invalid $invalid): int
    {
        return count($invalid->errors);
    }
}

/** Makes a pipeline: the short texts' choice. */
final class ShortText
{
    /** @return Pipeline<Text, string, NotAccepted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Text::class, 'short')
            ->pipe(static fn (Text $t): Text|NotAccepted => strlen($t->value) <= 3 ? $t : new NotAccepted())
            ->pipe(static fn (Text $t): string => 'short');
    }
}

/** Makes a pipeline: a text's length, or TooShort for an empty one. */
final class LengthOf
{
    /** @return Pipeline<Text, int, TooShort|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Text::class)->pipe(
            static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value),
        );
    }
}
