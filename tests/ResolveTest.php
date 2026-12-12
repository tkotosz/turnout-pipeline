<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Resolve;

use Closure;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

/** Steps, handlers and pipelines named by class: held until resolve(), then as if given as objects. */
final class ResolveTest extends TestCase
{
    public function testAStepNamedByClassIsTheObjectTheResolverGives(): void
    {
        $pipeline = Pipeline::for(Text::class, 'shout')->pipe(Shout::class);

        self::assertSame([Shout::class], $pipeline->unresolved());
        $resolved = $pipeline->resolve(self::resolver());
        self::assertSame([], $resolved->unresolved());
        self::assertEquals(new Text('HI!'), $resolved(new Text('hi')));
    }

    public function testAStepOrAPipelineNamedByAnInterfaceIsTheObjectTheResolverGivesForIt(): void
    {
        $resolve = static fn (string $class): object => match ($class) {
            Whispers::class => new Whisper(),
            MakesWhispering::class => new WhisperText(),
            default => throw new LogicException("not asked: $class"),
        };

        $step = Pipeline::for(Text::class)->pipe(Whispers::class);
        self::assertSame([Whispers::class], $step->unresolved());
        self::assertEquals(new Text('hi...'), $step->resolve($resolve)(new Text('HI')));

        $made = Pipeline::for(Text::class)->pipe(Pipeline::choose(MakesWhispering::class));
        self::assertSame([MakesWhispering::class], $made->unresolved());
        self::assertSame('hi...', $made->resolve($resolve)(new Text('HI')));
    }

    public function testEveryPlaceTakingAStepOrAPipelineTakesAClass(): void
    {
        $resolve = self::resolver();
        $text = new Text('hi');

        $tee = Pipeline::for(Text::class)->tee(Remember::class)->resolve($resolve);
        self::assertSame($text, $tee($text));
        $handled = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): TooShort => new TooShort())
            ->pipeError(AnswerTooShort::class)
            ->resolve($resolve);
        self::assertEquals(new Text('too short'), $handled($text));

        // a class that makes a pipeline, where a step, an action or a handler goes: its pipeline
        $made = Pipeline::for(Text::class)->pipe(LengthOf::class)->resolve($resolve);
        self::assertSame(2, $made($text));
        $made = Pipeline::for(Text::class)->tee(LengthOf::class)->resolve($resolve);
        self::assertSame($text, $made($text));
        $made = Pipeline::for(Text::class)
            ->pipe(static fn (Text $t): TooShort => new TooShort())
            ->pipeError(AnswerTooShortMade::class)
            ->resolve($resolve);
        self::assertEquals(new Text('made: too short'), $made($text));

        // and in each construct
        self::assertSame(2, Pipeline::choose(Long::class, LengthOf::class)->resolve($resolve)($text));
        self::assertInstanceOf(NoneAccepted::class, Pipeline::choose(Long::class)->resolve($resolve)($text));
        self::assertSame([1, 3], Pipeline::each(LengthOf::class)->resolve($resolve)([new Text('a'), new Text('abc')]));
        self::assertInstanceOf(
            Invalid::class,
            Pipeline::validateEach(LengthOf::class)->resolve($resolve)([new Text(''), new Text('')]),
        );
        self::assertSame(
            ['length' => 2, 'shout' => 'HI!'],
            Pipeline::all(['length' => LengthOf::class, 'shout' => ShoutText::class])->resolve($resolve)($text),
        );
        self::assertSame(
            ['length' => 2],
            Pipeline::validateAll(['length' => LengthOf::class])->resolve($resolve)($text),
        );
        // made into an object, resolved: the class kept
        self::assertEquals(
            new LengthAndShout(2, 'HI!'),
            Pipeline::all(['length' => LengthOf::class, 'shout' => ShoutText::class], into: LengthAndShout::class)
                ->resolve($resolve)($text),
        );
        self::assertEquals(
            new LengthAndShout(2, 'HI!'),
            Pipeline::validateAll(
                ['length' => LengthOf::class, 'shout' => ShoutText::class],
                into: LengthAndShout::class,
            )->resolve($resolve)($text),
        );
    }

    public function testAResolvedPipelineIsTheOneBuiltFromObjects(): void
    {
        $byClass = Pipeline::for(Text::class, 'words')
            ->pipe(Shout::class)
            ->tee(Remember::class)
            ->pipe(Pipeline::choose(Long::class, LengthOf::class)->named('pick'))
            ->pipeError(AnswerTooShort::class);
        $byObject = Pipeline::for(Text::class, 'words')
            ->pipe(new Shout(new Suffix('!')))
            ->tee(new Remember())
            ->pipe(Pipeline::choose(new Long(), new LengthOf())->named('pick'))
            ->pipeError(new AnswerTooShort());

        self::assertEquals(
            self::unplaced($byObject->describe()),
            self::unplaced($byClass->resolve(self::resolver())->describe()),
        );
        // a construct of classes takes its name and its input from what they make, once made
        $constructs = ['each' => Pipeline::each(...), 'validateEach' => Pipeline::validateEach(...)];
        foreach ($constructs as $construct => $make) {
            self::assertEquals(
                self::unplaced($make(new LengthOf())->describe()),
                self::unplaced($make(LengthOf::class)->resolve(self::resolver())->describe()),
                $construct,
            );
        }
        // all takes pipelines, not what makes them: one made beforehand does not know its class
        $byClass = Pipeline::all(['n' => LengthOf::class])
            ->resolve(self::resolver())
            ->describe()
            ->steps[0]->holds['n'] ?? null;
        $made = Pipeline::all(['n' => (new LengthOf())()])->describe()->steps[0]->holds['n'] ?? null;
        self::assertEquals(
            [$made?->name, $made?->inputType, $made?->steps],
            [$byClass?->name, $byClass?->inputType, $byClass?->steps],
        );
        self::assertSame([LengthOf::class, null], [$byClass?->madeBy, $made?->madeBy]);
    }

    public function testAnUnresolvedPipelineIsDescribedFromItsClasses(): void
    {
        $steps = Pipeline::for(Text::class, 'words')->pipe(Shout::class)->pipe(LengthOf::class)->describe()->steps;

        self::assertSame(
            ['step', Shout::class, Text::class, Text::class, true],
            [$steps[0]->kind, $steps[0]->label, $steps[0]->inputType, $steps[0]->outputType, $steps[0]->noThrow],
        );
        // what a class makes is not known before it is made: a pipeline of no steps, taking anything
        self::assertSame(['pipeline', LengthOf::class, false], [$steps[1]->kind, $steps[1]->label, $steps[1]->noThrow]);
        self::assertEquals(
            [new PipelineDescription('LengthOf', 'mixed', [], LengthOf::class, ...self::where(LengthOf::class))],
            $steps[1]->holds,
        );
        self::assertSame('mixed', Pipeline::choose(LengthOf::class)->describe()->inputType);
    }

    public function testEachClassToResolveIsListedOnce(): void
    {
        $pipeline = Pipeline::for(Text::class)
            ->pipe(Shout::class)
            ->tee(Remember::class)
            ->pipe(Shout::class)
            ->pipe(Pipeline::choose(LengthOf::class, LengthOf::class));

        self::assertSame([Shout::class, Remember::class, LengthOf::class], $pipeline->unresolved());
    }

    public function testWhatAClassMakesIsMadeOnceForEveryPlaceNamingIt(): void
    {
        Counted::$made = 0;
        $pipeline = Pipeline::for(Text::class)
            ->pipe(Pipeline::choose(Counted::class))
            ->pipe(static fn (int $n): Text => new Text((string) $n))
            ->pipe(Pipeline::choose(Counted::class));

        self::assertSame(1, $pipeline->resolve(self::resolver())(new Text('abc')));
        self::assertSame(1, Counted::$made);
    }

    public function testATeeOrAHandlerMadeByAClassIsDescribedByTheClass(): void
    {
        $pipeline = Pipeline::for(Text::class)
            ->tee(LengthOf::class)
            ->pipe(static fn (Text $t): TooShort => new TooShort())
            ->pipeError(AnswerTooShortMade::class);
        $kinds = static fn (Pipeline $p): array => array_map(
            static fn (StepDescription $s): array => [$s->kind, $s->label, $s->noThrow],
            [$p->describe()->steps[0], $p->describe()->steps[2]],
        );
        $expected = [['tee', LengthOf::class, false], ['handler', AnswerTooShortMade::class, false]];

        self::assertSame($expected, $kinds($pipeline), 'named');
        self::assertSame($expected, $kinds($pipeline->resolve(self::resolver())), 'made');
    }

    public function testAClassNamedIsDescribedWhereItIsWrittenBeforeAndAfterResolving(): void
    {
        $pipeline = Pipeline::for(Text::class, 'words')->pipe(Shout::class)->pipe(LengthOf::class);
        $where = static fn (Pipeline $p): array => array_map(
            static fn ($step): array => [$step->label, $step->file, $step->line],
            $p->describe()->steps,
        );
        $shout = new ReflectionMethod(Shout::class, '__invoke');
        $length = new ReflectionMethod(LengthOf::class, '__invoke');
        $expected = [
            [Shout::class, __FILE__, $shout->getStartLine()],
            [LengthOf::class, __FILE__, $length->getStartLine()],
        ];

        self::assertSame($expected, $where($pipeline));
        self::assertSame($expected, $where($pipeline->resolve(self::resolver())));
    }

    public function testRunningAnUnresolvedPipelineIsAMistake(): void
    {
        $pipeline = Pipeline::for(Text::class, 'words')->pipe(Shout::class)->pipe(LengthOf::class);

        self::assertSame([Shout::class, LengthOf::class], $pipeline->unresolved());
        $this->expectExceptionObject(
            new LogicException('words: Shout, LengthOf are named by class: resolve() the pipeline first'),
        );
        $pipeline(new Text('hi'));
    }

    public function testWhatAClassMakesIsResolvedToo(): void
    {
        $resolved = Pipeline::choose(Routes::class)->resolve(self::resolver());

        self::assertSame([], $resolved->unresolved());
        self::assertEquals(new Text('HI!'), $resolved(new Text('hi')));
    }

    public function testTheResolverIsAskedOnceForEachClass(): void
    {
        $asked = [];
        $resolver = static function (string $class) use (&$asked): object {
            $asked[] = $class;

            return self::resolver()($class);
        };
        Pipeline::for(Text::class)
            ->pipe(Shout::class)
            ->pipe(Shout::class)
            ->pipe(Pipeline::choose(LengthOf::class, LengthOf::class))
            ->resolve($resolver);

        self::assertSame([Shout::class, LengthOf::class], $asked);
    }

    public function testAPipelineNamingNoClassIsGivenBackAsItIs(): void
    {
        $pipeline = Pipeline::for(Text::class)->pipe(new Remember());

        self::assertSame(
            $pipeline,
            $pipeline->resolve(static fn (string $class): never => throw new LogicException('not asked')),
        );
    }

    public function testAResolverGivingAnotherClassIsAnError(): void
    {
        $this->expectExceptionObject(
            new InvalidArgumentException('resolve: the resolver gives ' . Remember::class . ' for ' . Shout::class),
        );
        Pipeline::for(Text::class)->pipe(Shout::class)->resolve(static fn (string $class): object => new Remember());
    }

    public function testAPipelineStandsInForTheOneAClassMakesWhenTheResolverGivesIt(): void
    {
        $standIn = Pipeline::for(Text::class, 'stand-in')
            ->pipe(static fn (Text $t): string => "stood in for {$t->value}");
        $resolver = static fn (string $class): object => $class === ShoutText::class
            ? $standIn
            : self::resolver()($class);

        $resolved = Pipeline::for(Text::class)->pipe(ShoutText::class)->resolve($resolver);

        self::assertSame('stood in for hi', $resolved(new Text('hi')));
        self::assertSame('stand-in', $resolved->describe()->steps[0]->holds[0]->name ?? null, 'described as itself');
    }

    public function testAPipelineStandsInWithinAConstructToo(): void
    {
        $standIn = Pipeline::for(Text::class)->pipe(static fn (Text $t): string => 'stood in');
        $resolver = static fn (string $class): object => $class === ShoutText::class
            ? $standIn
            : self::resolver()($class);

        $resolved = Pipeline::choose(ShoutText::class)->resolve($resolver);

        self::assertSame('stood in', $resolved(new Text('hi')));
    }

    public function testAStepNamedByClassCanNotBeAPipeline(): void
    {
        $this->expectExceptionObject(
            new InvalidArgumentException('resolve: the resolver gives ' . Pipeline::class . ' for ' . Shout::class),
        );
        Pipeline::for(Text::class)
            ->pipe(Shout::class)
            ->resolve(static fn (string $class): object => Pipeline::for(Text::class));
    }

    public function testAClassMakingItsOwnPipelineAgainIsAnError(): void
    {
        $this->expectExceptionObject(new LogicException('resolve: Loop makes a pipeline that names Loop itself'));
        Pipeline::choose(Loop::class)->resolve(self::resolver());
    }

    /** @return iterable<string, array{Closure(): mixed, string}> */
    public static function mistakes(): iterable
    {
        // each a mistake PHPStan reports too; checked here as it runs, for code PHPStan does not see
        yield 'a class with no __invoke()' => [
            // @phpstan-ignore turnout.className
            static fn (): mixed => Pipeline::for(Text::class)->pipe(Suffix::class),
            'pipe: Suffix has no __invoke(): it is no step, and makes no pipeline',
        ];
        yield 'a string naming nothing' => [
            // @phpstan-ignore argument.type, argument.templateType
            static fn (): mixed => Pipeline::for(Text::class)->tee('Nothing\Here'),
            "tee: 'Nothing\\Here' names no class, and is no callable",
        ];
        yield 'a step where a pipeline goes' => [
            // @phpstan-ignore turnout.className
            static fn (): mixed => Pipeline::choose(Shout::class),
            'choose: Shout makes no pipeline: its __invoke() must take nothing and return a Pipeline',
        ];
        yield 'a step as a part' => [
            // @phpstan-ignore turnout.className
            static fn (): mixed => Pipeline::all(['shout' => Shout::class]),
            'all: Shout makes no pipeline: its __invoke() must take nothing and return a Pipeline',
        ];
        yield 'a string naming nothing where a pipeline goes' => [
            // @phpstan-ignore argument.type, argument.templateType, argument.templateType, argument.templateType
            static fn (): mixed => Pipeline::choose('Nothing\Here'),
            "choose: 'Nothing\\Here' names no class, and is no callable",
        ];
        $parts = "all: give the parts by name, as in all(['user' => \$findUser, 'orders' => \$findOrders])";
        yield 'a string naming nothing as a part' => [
            // @phpstan-ignore argument.type, argument.templateType
            static fn (): mixed => Pipeline::all(['shout' => 'Nothing\Here']),
            $parts,
        ];
        yield 'what makes a pipeline as a part, not a class' => [
            // @phpstan-ignore argument.type, argument.templateType
            static fn (): mixed => Pipeline::all(['shout' => static fn (): Pipeline => Pipeline::for(Text::class)]),
            $parts,
        ];
        // @phpstan-ignore argument.type, argument.templateType
        yield 'a part not named' => [static fn (): mixed => Pipeline::all([Pipeline::for(Text::class)]), $parts];
    }

    /** @param Closure(): mixed $build */
    #[DataProvider('mistakes')]
    public function testAClassThatIsNoStepOrMakesNoPipelineIsAnErrorAtOnce(Closure $build, string $message): void
    {
        $this->expectExceptionObject(new InvalidArgumentException($message));
        $build();
    }

    /** @return array{?string, ?int} where a class's __invoke() is written */
    private static function where(string $class): array
    {
        $invoke = new ReflectionMethod($class, '__invoke');

        return [(string) $invoke->getFileName(), (int) $invoke->getStartLine()];
    }

    /**
     * The description without where its constructs are written: the two pipelines compared are
     * written on different lines.
     */
    private static function unplaced(PipelineDescription $pipeline): PipelineDescription
    {
        $steps = array_map(static fn (StepDescription $step): StepDescription => new StepDescription(
            $step->kind,
            $step->label,
            $step->inputType,
            $step->outputType,
            array_map(self::unplaced(...), $step->holds),
            $step->noThrow,
            $step->name,
            in_array($step->kind, ['choose', 'all', 'validateAll', 'each', 'validateEach'], true) ? null : $step->file,
            in_array($step->kind, ['choose', 'all', 'validateAll', 'each', 'validateEach'], true) ? null : $step->line,
            $step->templates,
            $step->effects,
        ), $pipeline->steps);

        return new PipelineDescription(
            $pipeline->name,
            $pipeline->inputType,
            $steps,
            $pipeline->madeBy,
            $pipeline->file,
            $pipeline->line,
        );
    }

    /** @return Closure(string): object a container, as small as can be: every class has what it needs */
    private static function resolver(): Closure
    {
        return static fn (string $class): object => match ($class) {
            Shout::class => new Shout(new Suffix('!')),
            Routes::class => new Routes(),
            default => new $class(),
        };
    }
}

final readonly class Text
{
    #[NoThrow]
    public function __construct(public string $value)
    {
    }
}

final class TooShort implements DomainError
{
}

final readonly class Suffix
{
    public function __construct(public string $value)
    {
    }
}

/** A step named by its interface: the resolver gives the class implementing it. */
interface Whispers
{
    public function __invoke(Text $text): Text;
}

final readonly class Whisper implements Whispers
{
    public function __invoke(Text $text): Text
    {
        return new Text(strtolower($text->value) . '...');
    }
}

/** What makes a pipeline, named by its interface. */
interface MakesWhispering
{
    /** @return Pipeline<Text, string, BrokenPipe> */
    public function __invoke(): Pipeline;
}

final class WhisperText implements MakesWhispering
{
    /** @return Pipeline<Text, string, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Text::class)->pipe(Whispers::class)->pipe(static fn (Text $t): string => $t->value);
    }
}

#[NoThrow]
final readonly class Shout
{
    public function __construct(private Suffix $suffix)
    {
    }

    public function __invoke(Text $text): Text
    {
        return new Text(strtoupper($text->value) . $this->suffix->value);
    }
}

final class Remember
{
    public function __invoke(Text $text): void
    {
    }
}

final class AnswerTooShort
{
    public function __invoke(TooShort $error): Text
    {
        return new Text('too short');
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

/** Makes a pipeline (a text's length), counting how many times it did. */
final class Counted
{
    public static int $made = 0;

    /** @return Pipeline<Text, int, never> */
    public function __invoke(): Pipeline
    {
        ++self::$made;

        return Pipeline::for(Text::class)->pipe(#[NoThrow] static function (Text $t): int {
            return strlen($t->value);
        });
    }
}

/** Makes a pipeline: shouting, by class. */
/** What the parts of an all are made into, resolved. */
final readonly class LengthAndShout
{
    public function __construct(public int $length, public string $shout)
    {
    }
}

final class ShoutText
{
    /** @return Pipeline<Text, string, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Text::class)->pipe(Shout::class)->pipe(static fn (Text $t): string => $t->value);
    }
}

/** Makes a pipeline: only for long texts. */
final class Long
{
    /** @return Pipeline<Text, string, NotAccepted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Text::class, 'long')
            ->pipe(static fn (Text $t): Text|NotAccepted => strlen($t->value) > 5 ? $t : new NotAccepted())
            ->pipe(static fn (Text $t): string => 'long');
    }
}

/** Makes a handler pipeline, by class. */
final class AnswerTooShortMade
{
    /** @return Pipeline<TooShort, Text, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(TooShort::class)->pipe(static fn (TooShort $e): Text => new Text('made: too short'));
    }
}

/** Makes a pipeline naming classes itself. */
final class Routes
{
    /** @return Pipeline<Text, Text, never> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Text::class, 'routes')->pipe(Shout::class);
    }
}

/** Makes a pipeline naming itself: it would never end. */
final class Loop
{
    /** @return Pipeline<Text, mixed, DomainError> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Text::class)->pipe(Pipeline::choose(self::class));
    }
}
