<?php

declare(strict_types=1);

namespace Pipeline\Tests;

use PHPUnit\Framework\TestCase;
use Pipeline\BrokenPipe;
use Pipeline\Construct;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Invalid;
use Pipeline\NoneAccepted;
use Pipeline\NotAccepted;
use Pipeline\Observer;
use Pipeline\Pipeline;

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

final readonly class Pair
{
    public function __construct(public int $length, public string $upper)
    {
    }
}

/** The runtime: the two tracks, handlers, exceptions, the constructs, descriptions, the observer. */
final class PipelineTest extends TestCase
{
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
        self::assertInstanceOf(TooLong::class, $pipeline(new Text('too long')), 'an error the pipeline does not start from passes by');
        self::assertSame(['logged'], $seen);

        $handled = $pipeline->describe()->steps[1];
        self::assertSame(['handler', 'Answer too short', TooShort::class], [$handled->kind, $handled->label, $handled->input]);
        self::assertSame(['Answer too short'], array_map(static fn (\Pipeline\Description\PipelineDescription $held): string => $held->name, array_values($handled->holds)));
    }

    public function testAnExceptionInAStepBecomesABrokenPipeNamingTheStep(): void
    {
        $pipeline = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): string => throw new \RuntimeException('boom'));

        $result = $pipeline(new Text('x'));

        self::assertInstanceOf(BrokenPipe::class, $result);
        self::assertSame('boom', $result->exception->getMessage());
        self::assertStringStartsWith('closure at PipelineTest.php:', $result->step);
    }

    public function testAnExceptionInAHandlerGoesOn(): void
    {
        $pipeline = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): TooShort => new TooShort())
            ->pipeError(static fn (TooShort $e): string => throw new \LogicException('handling failed'));

        $this->expectExceptionMessage('handling failed');
        $pipeline(new Text('x'));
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
        $choose = Construct::choose($short, $long);

        self::assertSame(['short', 'long'], [$choose(new Text('abc')), $choose(new Text('abcd'))]);
        self::assertInstanceOf(NoneAccepted::class, Construct::choose($empty)(new Text('x')));
    }

    public function testEachGivesTheValuesOrTheFirstError(): void
    {
        $length = Pipeline::for(Text::class)->pipe(static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value));
        $each = Construct::each($length);

        self::assertSame([1, 2], $each([new Text('a'), new Text('bb')]));
        self::assertInstanceOf(TooShort::class, $each([new Text('a'), new Text(''), new Text('ccc')]));
    }

    public function testAllCombinesThePartsValuesInOrder(): void
    {
        $length = Pipeline::for(Text::class)->pipe(static fn (Text $t): int => strlen($t->value));
        $upper = Pipeline::for(Text::class)->pipe(static fn (Text $t): string|TooShort => $t->value === '' ? new TooShort() : strtoupper($t->value));
        $all = Construct::all($length, $upper)->into(static fn (int $length, string $upper): Pair => new Pair($length, $upper));

        self::assertEquals(new Pair(2, 'HI'), $all(new Text('hi')));
        self::assertInstanceOf(TooShort::class, $all(new Text('')), 'the first part that fails gives its error');
    }

    public function testTheCombiningFunctionMayGiveAnErrorAndAnExceptionInItIsABrokenPipe(): void
    {
        $length = Pipeline::for(Text::class)->pipe(static fn (Text $t): int => strlen($t->value));

        self::assertInstanceOf(TooLong::class, Construct::all($length)->into(static fn (int $n): int|TooLong => $n > 3 ? new TooLong() : $n)(new Text('long')));
        self::assertInstanceOf(BrokenPipe::class, Construct::all($length)->into(static fn (int $n): int => intdiv(1, $n))(new Text('')));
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
        $returns = Pipeline::for(Text::class)->tee(static fn (Text $t): ?TooShort => $t->value === '' ? new TooShort() : null);
        $throws = Pipeline::for(Text::class)->tee(static fn (Text $t): never => throw new \RuntimeException('mail down'));

        self::assertInstanceOf(TooShort::class, $returns(new Text('')));
        self::assertEquals(new Text('x'), $returns(new Text('x')));
        self::assertInstanceOf(BrokenPipe::class, $throws(new Text('x')));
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
        $validate = Construct::validateAll($notEmpty, $short)->into(static fn (string $s, int $n): Pair => new Pair($n, $s));

        self::assertEquals(new Pair(2, 'hi'), $validate(new Text('hi')));
        $invalid = $validate(new Text('toolong'));
        self::assertInstanceOf(Invalid::class, $invalid);
        self::assertEquals([1 => new TooLong()], $invalid->errors, 'by the position of the part');
        $ran = [];
        $empty = Pipeline::for(Text::class)->pipe(static fn (Text $t): TooShort => new TooShort());
        $both = Construct::validateAll($empty, $short)->into(static fn (string $s, int $n): Pair => new Pair($n, $s));
        self::assertEquals(new Invalid([new TooShort()]), $both(new Text('x')), 'the second part worked: only the first error');
        self::assertSame(['short'], $ran, 'every part ran');
    }

    public function testValidateEachRunsEveryItemAndGivesEveryErrorByItem(): void
    {
        $length = Pipeline::for(Text::class)->pipe(static fn (Text $t): int|TooShort => $t->value === '' ? new TooShort() : strlen($t->value));
        $validate = Construct::validateEach($length);

        self::assertSame([1, 2], $validate([new Text('a'), new Text('bb')]));
        self::assertEquals(new Invalid([1 => new TooShort(), 3 => new TooShort()]), $validate([new Text('a'), new Text(''), new Text('c'), new Text('')]));
    }

    public function testABrokenPipeIsNotAValidationProblem(): void
    {
        $breaks = Pipeline::for(Text::class)->pipe(static fn (Text $t): int => throw new \RuntimeException('db down'));
        $short = Pipeline::for(Text::class)->pipe(static fn (Text $t): TooShort => new TooShort());

        self::assertInstanceOf(BrokenPipe::class, Construct::validateAll($short, $breaks)->into(static fn (int $a, int $b): int => $a + $b)(new Text('x')));
        self::assertInstanceOf(BrokenPipe::class, Construct::validateEach($breaks)([new Text('x')]));
    }

    public function testConstructsNestAsSteps(): void
    {
        $length = Pipeline::for(Text::class)->pipe(static fn (Text $t): int => strlen($t->value));
        $pipeline = Pipeline::for(Text::class)
            ->pipe(Construct::all($length, Pipeline::for(Text::class)->pipe(static fn (Text $t): string => strtoupper($t->value)))->into(static fn (int $n, string $s): Pair => new Pair($n, $s)))
            ->pipe(static fn (Pair $p): string => "$p->upper:$p->length");

        self::assertSame('HI:2', $pipeline(new Text('hi')));
    }

    public function testAPipelineDescribesItself(): void
    {
        $inner = Pipeline::for(Text::class, 'Inner')->pipe(new Upper());
        $pipeline = Pipeline::for(Text::class, 'Outer')
            ->pipe($inner)
            ->pipe(static fn (string $s): int => strlen($s))
            ->pipeError(static fn (TooShort $e): int => 0);

        $description = $pipeline->describe();

        self::assertSame(['Outer', Text::class], [$description->name, $description->input]);
        self::assertSame(['pipeline', 'step', 'handler'], array_map(static fn (StepDescription $s): string => $s->kind, $description->steps));
        self::assertSame([Upper::class, Text::class, 'string'], [$description->steps[0]->holds[0]->steps[0]->label, $description->steps[0]->holds[0]->steps[0]->input, $description->steps[0]->holds[0]->steps[0]->output]);
        self::assertSame(['string', 'int'], [$description->steps[1]->input, $description->steps[1]->output]);
        self::assertSame(TooShort::class, $description->steps[2]->input);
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

            public function failed(StepDescription $step, \Throwable $exception): void
            {
                $this->seen[] = "failed $step->kind";
            }
        };
        $pipeline = Pipeline::for(Text::class)
            ->pipe(Pipeline::for(Text::class)->pipe(new Upper()))
            ->pipe(static fn (string $s): int => throw new \RuntimeException('no'))
            ->pipeError(static fn (BrokenPipe $e): int => -1);

        self::assertSame(-1, $pipeline->run(new Text('a'), $observer));
        self::assertSame(['start pipeline', 'start step', 'gave step', 'gave pipeline', 'start step', 'failed step', 'start handler', 'gave handler'], $observer->seen);
    }
}

final class Upper
{
    public function __invoke(Text $text): string
    {
        return strtoupper($text->value);
    }
}
