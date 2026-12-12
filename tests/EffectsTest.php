<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Effects;

use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Throwable;
use Tkotosz\NoThrow\NoThrow;
use Tkotosz\Types\Type;
use Turnout\Pipeline\Answer;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\AnswersBy;
use Turnout\Pipeline\Ask;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Effects;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\ObservesEffects;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Progress;
use Turnout\Pipeline\Report;
use Turnout\Pipeline\Stop;
use Turnout\Pipeline\Tests\Documents;
use Turnout\Pipeline\Trace\Recorder;
use Turnout\Pipeline\Waiting;
use TypeError;

final readonly class Pattern
{
    public function __construct(public string $prefix)
    {
    }
}

final readonly class Matches
{
    /** @param list<string> $names */
    public function __construct(public array $names)
    {
    }
}

final readonly class Deleted
{
    /** @param list<string> $names */
    public function __construct(public array $names)
    {
    }
}

final readonly class NotConfirmed implements DomainError
{
    /** @param list<string> $names */
    public function __construct(public array $names)
    {
    }
}

/** @implements Effect<bool> */
final readonly class ConfirmDeletion implements Effect
{
    /** @param list<string> $names */
    public function __construct(public array $names)
    {
    }
}

/** @implements Effect<string> */
final readonly class AskPassword implements Effect
{
}

/** A line written as it comes: a report the trace does not keep. */
final readonly class Line implements Report
{
    public function __construct(public string $text)
    {
    }
}

final class Store
{
    /** @param list<string> $names */
    public function __construct(public array $names)
    {
    }
}

final readonly class FindMatches
{
    public function __construct(private Store $store)
    {
    }

    public function __invoke(Pattern $pattern): Matches
    {
        return new Matches(array_values(array_filter(
            $this->store->names,
            static fn (string $n): bool => str_starts_with($n, $pattern->prefix),
        )));
    }
}

final readonly class DeleteMatches
{
    public function __construct(private Store $store)
    {
    }

    /** @return Generator<int, ConfirmDeletion|Progress, mixed, Deleted|NotConfirmed> */
    #[Effects]
    public function __invoke(Matches $matches): Generator
    {
        $confirmed = yield from Ask::for(new ConfirmDeletion($matches->names));
        if ($confirmed !== true) {
            return new NotConfirmed($matches->names);
        }
        foreach ($matches->names as $i => $name) {
            $this->store->names = array_values(array_diff($this->store->names, [$name]));
            yield new Progress($i + 1, count($matches->names), 'Deleting');
        }

        return new Deleted($matches->names);
    }
}

/** DeleteMatches without #[Effects]: its generator is a value, its code never runs. */
final readonly class DeleteMatchesUnmarked
{
    /** @return Generator<int, ConfirmDeletion, mixed, Deleted> */
    public function __invoke(Matches $matches): Generator
    {
        yield new ConfirmDeletion($matches->names);

        return new Deleted($matches->names);
    }
}

/** The confirmation a request carries: the names it confirms, or none. */
final readonly class Request
{
    /** @param list<string>|null $confirm */
    public function __construct(public string $prefix, public ?array $confirm = null)
    {
    }
}

/** A request's confirmation as answers: yes when it confirms exactly the names found. */
final readonly class ConfirmFromRequest
{
    /** @return list<Answer<*>> */
    public function __invoke(Request $request): array
    {
        return [
            Answer::to(
                ConfirmDeletion::class,
                static fn (ConfirmDeletion $q): ?bool
                    => $request->confirm === null ? null : $request->confirm === $q->names,
            ),
        ];
    }
}

final class EffectsTest extends TestCase
{
    /** @return Pipeline<Pattern, Deleted, NotConfirmed|BrokenPipe> */
    private static function deleteMatching(Store $store): Pipeline
    {
        return Pipeline::for(Pattern::class, 'Delete matching')
            ->pipe(new FindMatches($store))
            ->pipe(new DeleteMatches($store));
    }

    private static function yes(): AnswersBy
    {
        return new AnswersBy(Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => true));
    }

    public function testAQuestionIsAnsweredAndTheStepGivesWhatItReturns(): void
    {
        $store = new Store(['ada', 'alan', 'grace']);
        $answers = self::yes();

        self::assertEquals(
            new Deleted(['ada', 'alan']),
            self::deleteMatching($store)->run(new Pattern('a'), null, $answers),
        );
        self::assertSame(['grace'], $store->names);
        self::assertEquals(
            [new ConfirmDeletion(['ada', 'alan'])],
            $answers->asked(),
            'the question asked, the reports left out',
        );
    }

    public function testAnAnswerNoAndNoAnswerAreTheStepsOwnError(): void
    {
        $store = new Store(['ada', 'alan']);
        $no = new AnswersBy(Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => false));

        self::assertEquals(
            new NotConfirmed(['ada', 'alan']),
            self::deleteMatching($store)->run(new Pattern('a'), null, $no),
        );
        self::assertEquals(
            new NotConfirmed(['ada', 'alan']),
            self::deleteMatching($store)->run(new Pattern('a')),
            'no answers given',
        );
        self::assertEquals(
            new NotConfirmed(['ada', 'alan']),
            self::deleteMatching($store)(new Pattern('a')),
            'run as a callable',
        );
        self::assertEquals(
            new NotConfirmed(['ada', 'alan']),
            self::deleteMatching($store)->run(new Pattern('a'), null, new AnswersBy()),
            'no answer for that question',
        );
        self::assertSame(['ada', 'alan'], $store->names);
    }

    public function testReportsReachTheAnswers(): void
    {
        $reports = [];
        $answers = new AnswersBy(
            Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => true),
            Answer::to(Progress::class, static function (Progress $p) use (&$reports): null {
                $reports[] = "$p->done/$p->total $p->label";

                return null;
            }),
        );
        self::deleteMatching(new Store(['ada', 'alan']))->run(new Pattern('a'), null, $answers);

        self::assertSame(['1/2 Deleting', '2/2 Deleting'], $reports);
    }

    public function testAnAnswerForAParentClassOrAnInterfaceAnswersIt(): void
    {
        $lines = [];
        $answers = new AnswersBy(Answer::to(Report::class, static function (Report $r) use (&$lines): null {
            $lines[] = $r::class;

            return null;
        }));
        Pipeline::for(Type::string())->pipe(#[Effects] static function (string $s): Generator {
            yield new Line($s);
            yield new Progress(1);

            return $s;
        })->run('x', null, $answers);

        self::assertSame([Line::class, Progress::class], $lines);
    }

    public function testAStepAskedToStopAtAReportClosesWhatItOpenedAndGivesItsValue(): void
    {
        $lines = [];
        $closed = false;
        $answers = new AnswersBy(Answer::to(Line::class, static function (Line $l) use (&$lines): ?Stop {
            $lines[] = $l->text;

            return count($lines) === 3 ? new Stop() : null;
        }));
        $follow = Pipeline::for(Type::string(), 'Follow')->pipe(
            /** @return Generator<int, Line|Waiting, mixed, int> */
            #[Effects] static function (string $prefix) use (&$closed): Generator {
                for ($n = 1;; ++$n) {
                    if ($n % 2 === 0 && (yield from Ask::for(new Waiting())) instanceof Stop) {
                        break;
                    }
                    if ((yield from Ask::for(new Line("$prefix $n"))) instanceof Stop) {
                        break;
                    }
                }
                $closed = true;

                return $n;
            },
        );
        $recorder = new Recorder($follow);
        $result = $follow->run('line', $recorder, $answers);

        self::assertSame(3, $result, 'stopped at the third line');
        self::assertSame(['line 1', 'line 2', 'line 3'], $lines);
        self::assertTrue($closed);
        self::assertSame(
            ['in', 'out'],
            array_column($recorder->trace('line', $result)['events'], 'event'),
            'the lines and the waiting not kept',
        );
    }

    public function testAStepThatCannotStopIgnoresTheAnswer(): void
    {
        $stop = new AnswersBy(Answer::to(Report::class, static fn (Report $r): Stop => new Stop()));

        self::assertEquals(
            new Deleted(['ada', 'alan']),
            self::deleteMatching(new Store(['ada', 'alan']))->run(new Pattern('a'), null, new AnswersBy(
                Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => true),
                Answer::to(Progress::class, static fn (Progress $p): Stop => new Stop()),
            )),
            'its progress answered Stop, every user deleted',
        );
        self::assertSame('x', Pipeline::for(Type::string())->pipe(#[Effects] static function (string $s): Generator {
            yield new Line($s);

            return $s;
        })->run('x', null, $stop));
    }

    public function testEffectsReachNestedPipelinesEachItemAndEveryConstruct(): void
    {
        $answers = self::yes();
        $item = Pipeline::for(Type::string())->pipe(#[Effects] static function (string $name): Generator {
            $sure = yield from Ask::for(new ConfirmDeletion([$name]));

            return $sure === true ? "$name deleted" : "$name kept";
        });
        $nested = Pipeline::for(Type::listOf(Type::string()))->pipe(
            Pipeline::for(Type::listOf(Type::string()), 'Nested')->pipe(Pipeline::each($item)),
        );
        $all = Pipeline::for(Type::string())->pipe(Pipeline::all(['one' => $item, 'two' => Pipeline::choose($item)]));

        self::assertSame(['ada deleted', 'alan deleted'], $nested->run(['ada', 'alan'], null, $answers));
        self::assertSame(['one' => 'x deleted', 'two' => 'x deleted'], $all->run('x', null, $answers));
        self::assertCount(4, $answers->asked());
    }

    public function testAnActionAndAHandlerMayAskToo(): void
    {
        $store = new Store(['ada']);
        $answers = self::yes();
        $tee = Pipeline::for(Matches::class)->tee(new DeleteMatches($store));
        self::assertEquals(
            new Matches(['ada']),
            $tee->run(new Matches(['ada']), null, $answers),
            'the action asked; the value goes on',
        );
        self::assertSame([], $store->names);

        $handled = Pipeline::for(Matches::class)
            ->pipe(static fn (Matches $m): NotConfirmed => new NotConfirmed($m->names))
            ->pipeError(
                /** @return Generator<int, ConfirmDeletion, mixed, string> */
                #[Effects] static function (NotConfirmed $e): Generator {
                    $sure = yield from Ask::for(new ConfirmDeletion($e->names));

                    return $sure === true ? 'asked again: yes' : 'asked again: no';
                },
            );
        self::assertSame('asked again: yes', $handled->run(new Matches(['bob']), null, $answers));
    }

    public function testAnAnswerThatThrowsIsABrokenPipeOfTheStepEvenOneMarkedNoThrow(): void
    {
        $broken = new class implements Answers {
            public function answer(Effect $effect): mixed
            {
                throw new RuntimeException('terminal gone');
            }
        };
        $result = self::deleteMatching(new Store(['ada']))->run(new Pattern('a'), null, $broken);
        self::assertInstanceOf(BrokenPipe::class, $result);
        self::assertSame(['terminal gone', DeleteMatches::class], [$result->exception->getMessage(), $result->step]);

        $noThrow = Pipeline::for(Type::string())->pipe(#[Effects] #[NoThrow] static function (string $s): Generator {
            // @phpstan-ignore noThrow.mayThrow (a yield hands over to whoever answers: here, the answers throw)
            yield new Progress(1);

            return $s;
        });
        self::assertInstanceOf(BrokenPipe::class, $noThrow->run('x', null, $broken));
    }

    public function testAMarkedStepGivingNoGeneratorOrYieldingNoEffectIsABrokenPipe(): void
    {
        // @phpstan-ignore turnout.effects (the mistake checked here)
        $noGenerator = Pipeline::for(Type::string())->pipe(#[Effects] static fn (string $s): string => $s);
        $result = $noGenerator('x');
        self::assertInstanceOf(BrokenPipe::class, $result);
        self::assertStringContainsString(
            'is marked #[Effects] but gave string, not a generator',
            $result->exception->getMessage(),
        );

        // @phpstan-ignore turnout.effects (the mistake checked here)
        $notAnEffect = Pipeline::for(Type::string())->pipe(#[Effects] static function (string $s): Generator {
            yield 'a line';

            return $s;
        });
        $result = $notAnEffect('x');
        self::assertInstanceOf(BrokenPipe::class, $result);
        self::assertStringContainsString('yielded string, not an Effect', $result->exception->getMessage());
    }

    public function testAGeneratorNotMarkedIsAValueAsALazyListIs(): void
    {
        $names = Pipeline::for(Type::listOf(Type::string()))
            ->pipe(
                /** @return Generator<int, string> */
                static function (array $names): Generator {
                    yield from $names;
                },
            )
            ->pipe(Pipeline::each(Pipeline::for(Type::string())->pipe(strtoupper(...))));

        self::assertSame(['ADA', 'ALAN'], $names(['ada', 'alan']));
    }

    public function testAStepFailingForItsOwnReasonHasNoHint(): void
    {
        $effect = Pipeline::for(ConfirmDeletion::class)->pipe(static function (ConfirmDeletion $q): never {
            throw new RuntimeException('store down');
        });
        $result = $effect(new ConfirmDeletion(['ada']));
        self::assertInstanceOf(BrokenPipe::class, $result, 'given an effect, but no TypeError');
        self::assertNull($result->hint);

        $value = Pipeline::for(Type::string())->pipe(static function (string $s): never {
            throw new TypeError('its own');
        });
        $result = $value('ada');
        self::assertInstanceOf(BrokenPipe::class, $result, 'a TypeError, but given a plain value');
        self::assertNull($result->hint);
    }

    public function testForgettingTheMarkFailsWhereItShowsWithAHint(): void
    {
        $store = new Store(['ada']);
        // @phpstan-ignore turnout.effects (the mistake checked here: PHPStan reports it)
        $next = Pipeline::for(Matches::class)
            ->pipe(new DeleteMatchesUnmarked())
            ->pipe(static fn (Deleted $d): int => count($d->names));
        $result = $next->run(new Matches(['ada']), null, self::yes());
        self::assertInstanceOf(BrokenPipe::class, $result, 'the next step: a TypeError');
        self::assertInstanceOf(TypeError::class, $result->exception);
        self::assertSame(
            'it was given a generator: '
            . 'if the step before yields effects (progress, questions), mark its __invoke() #[Effects]',
            $result->hint,
        );

        // @phpstan-ignore turnout.effects (the mistake checked here)
        $tee = Pipeline::for(Matches::class)->tee(new DeleteMatchesUnmarked());
        $result = $tee(new Matches(['ada']));
        self::assertInstanceOf(BrokenPipe::class, $result, 'an action: its generator would never run');
        self::assertSame(
            'DeleteMatchesUnmarked gave a generator, which never runs: an action is run for what it does',
            $result->exception->getMessage(),
        );
        self::assertSame('if it yields effects (progress, questions), mark its __invoke() #[Effects]', $result->hint);

        // @phpstan-ignore turnout.effects (the mistake checked here)
        $items = Pipeline::for(Matches::class)
            ->pipe(new DeleteMatchesUnmarked())
            // @phpstan-ignore argument.type (each is given a generator of effects)
            ->pipe(Pipeline::each(Pipeline::for(Type::string())->pipe(strtoupper(...))));
        $result = $items(new Matches(['ada']));
        self::assertInstanceOf(BrokenPipe::class, $result, 'each: its items are the effects');
        self::assertSame(
            'ConfirmDeletion is an effect, given on as a value: the step yielding it is not marked #[Effects]',
            $result->hint,
        );
        self::assertSame(['ada'], $store->names);
    }

    public function testAMarkedStepIsDescribedByItsEffectsAndWhatItsGeneratorReturns(): void
    {
        $step = self::deleteMatching(new Store([]))->describe()->steps[1];

        self::assertSame([ConfirmDeletion::class, Progress::class], $step->effects);
        self::assertSame(Deleted::class . '|' . NotConfirmed::class, $step->outputType);

        $document = PipelineExport::of(self::deleteMatching(new Store([]))->describe());
        Documents::assertValid($document);
        $stage = $document['stages'][1];
        self::assertSame(['ConfirmDeletion', 'Progress'], $stage['effects'] ?? null);
        self::assertSame(
            [['Deleted'], ['NotConfirmed'], ['NotConfirmed' => 'out']],
            [$stage['value'], $stage['errors'], (array) $stage['routes']],
        );
        self::assertArrayNotHasKey('effects', $document['stages'][0], 'a step not marked');
    }

    public function testATraceKeepsQuestionsWithTheirAnswersAndAStepsLastProgress(): void
    {
        $pipeline = self::deleteMatching(new Store(['ada', 'alan', 'bob']));
        $recorder = new Recorder($pipeline);
        $result = $pipeline->run(new Pattern('a'), $recorder, self::yes());
        $trace = $recorder->trace(new Pattern('a'), $result);
        Documents::assertValid($trace);

        $events = array_map(
            static fn (array $e): array => [
                $e['stage'],
                $e['event'],
                $e['value']['type'],
                $e['answer']['type'] ?? null,
                $e['progress'] ?? null,
            ],
            $trace['events'],
        );
        self::assertSame([
            ['0', 'in', 'Pattern', null, null],
            ['0', 'out', 'Matches', null, null],
            ['1', 'in', 'Matches', null, null],
            ['1', 'asked', 'ConfirmDeletion', 'bool', null],
            ['1', 'progress', 'Progress', null, ['done' => 2, 'total' => 2, 'label' => 'Deleting']],
            ['1', 'out', 'Deleted', null, null],
        ], $events, 'the last progress only, when the step ends; its numbers kept without values');
    }

    public function testAnAnswerIsKeptWhenValuesAreButMaskedForASecretQuestion(): void
    {
        $login = Pipeline::for(Type::string(), 'Log in')->pipe(
            /** @return Generator<int, AskPassword|Line, mixed, string> */
            #[Effects] static function (string $user): Generator {
                yield new Line('logging in');
                $password = yield from Ask::for(new AskPassword());

                return $password === null ? 'no password' : "$user logged in";
            },
        );
        $recorder = new Recorder($login, values: true);
        $answers = new AnswersBy(Answer::to(AskPassword::class, static fn (AskPassword $q): string => 'hunter2'));
        $trace = $recorder->trace('ada', $login->run('ada', $recorder, $answers));
        Documents::assertValid($trace);

        $asked = array_values(array_filter(
            $trace['events'],
            static fn (array $e): bool => $e['event'] !== 'in' && $e['event'] !== 'out',
        ));
        self::assertCount(1, $asked, 'the line, a report, is not kept');
        self::assertSame(['asked', '***'], [$asked[0]['event'], $asked[0]['answer']['text'] ?? null]);

        $confirm = self::deleteMatching(new Store(['ada']));
        $recorder = new Recorder($confirm, values: true);
        $trace = $recorder->trace(new Pattern('a'), $confirm->run(new Pattern('a'), $recorder, self::yes()));
        $asked = array_values(array_filter($trace['events'], static fn (array $e): bool => $e['event'] === 'asked'))[0];
        self::assertSame(['@' => 'ConfirmDeletion', 'names' => ['ada']], $asked['value']['full'] ?? null);
        self::assertSame(true, $asked['answer']['full'] ?? null);
    }

    public function testAnObserverOfEffectsIsToldEachEffectAndItsAnswer(): void
    {
        $observer = new class implements ObservesEffects {
            /** @var list<string> */
            public array $told = [];

            public function started(StepDescription $step, mixed $input): void
            {
            }

            public function gave(StepDescription $step, mixed $output): void
            {
            }

            public function failed(StepDescription $step, Throwable $exception): void
            {
            }

            public function effect(StepDescription $step, Effect $effect, mixed $answer): void
            {
                $this->told[] = (new ReflectionClass($effect))->getShortName() . ' → ' . var_export($answer, true);
            }
        };
        self::deleteMatching(new Store(['ada']))->run(new Pattern('a'), $observer, self::yes());

        self::assertSame(['ConfirmDeletion → true', 'Progress → NULL'], $observer->told);
    }

    /** @return Pipeline<Request, Deleted, NotConfirmed|BrokenPipe> */
    private static function deleteRequested(Store $store): Pipeline
    {
        return Pipeline::for(Request::class, 'Delete what the request confirms')
            ->pipe(static fn (Request $r): Pattern => new Pattern($r->prefix))
            ->pipe(self::deleteMatching($store));
    }

    public function testAnsweringAnswersFromTheInputAndTheRestGoesOnToTheRunsAnswers(): void
    {
        $store = new Store(['ada', 'alan', 'grace']);
        $reports = [];
        $run = new AnswersBy(
            Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => false),
            Answer::to(Progress::class, static function (Progress $p) use (&$reports): null {
                $reports[] = "$p->done/$p->total";

                return null;
            }),
        );
        $pipeline = Pipeline::for(Request::class)
            ->pipe(Pipeline::answering(new ConfirmFromRequest(), self::deleteRequested($store)));

        self::assertEquals(
            new NotConfirmed(['ada', 'alan']),
            $pipeline->run(new Request('a'), null, $run),
            'the request confirms nothing: its own answer (null) wins over the run\'s',
        );
        self::assertEquals(
            new NotConfirmed(['ada', 'alan']),
            $pipeline->run(new Request('a', ['ada']), null, $run),
            'it confirms other names',
        );
        self::assertSame(['ada', 'alan', 'grace'], $store->names);
        self::assertEquals(
            new Deleted(['ada', 'alan']),
            $pipeline->run(new Request('a', ['ada', 'alan']), null, $run),
        );
        self::assertSame(['grace'], $store->names);
        self::assertSame(['1/2', '2/2'], $reports, 'progress, not answered here, reached the run\'s answers');
        self::assertSame([], $run->asked(), 'the question never reached the run\'s answers');
        self::assertEquals(
            new Deleted([]),
            $pipeline->run(new Request('x', []), null),
            'no answers given to the run: the scope\'s own still answer',
        );
    }

    public function testTheNearestAnsweringAnswersAndTwoAnswerTheSameQuestionDifferently(): void
    {
        $item = Pipeline::for(Pattern::class)->pipe(#[Effects] static function (Pattern $p): Generator {
            $sure = yield from Ask::for(new ConfirmDeletion([$p->prefix]));

            return $sure === true ? "$p->prefix deleted" : "$p->prefix kept";
        });
        $yes = static fn (Pattern $p): array
            => [Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => true)];
        $no = static fn (Pattern $p): array
            => [Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => false)];
        $pipeline = Pipeline::for(Pattern::class)->pipe(Pipeline::all([
            'yes' => Pipeline::answering($yes, $item),
            'no' => Pipeline::answering($no, $item),
            'nested' => Pipeline::answering($yes, Pipeline::answering($no, $item)),
            'none' => Pipeline::answering(static fn (Pattern $p): array => [], $item),
        ]));

        self::assertSame(
            ['yes' => 'x deleted', 'no' => 'x kept', 'nested' => 'x kept', 'none' => 'x kept'],
            $pipeline->run(new Pattern('x')),
        );
    }

    public function testAnsweringAnswersByAParentClassOrInterfaceAndItsNullIsFinal(): void
    {
        $reports = [];
        $run = new AnswersBy(
            Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => true),
            Answer::to(Progress::class, static function (Progress $p) use (&$reports): null {
                $reports[] = 'the run\'s';

                return null;
            }),
        );
        $store = new Store(['ada']);
        $pipeline = Pipeline::for(Request::class)->pipe(Pipeline::answering(
            static fn (Request $r): array => [
                Answer::to(Report::class, static function (Report $r) use (&$reports): null {
                    $reports[] = 'the scope\'s';

                    return null;
                }),
                Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): ?bool => null),
            ],
            self::deleteRequested($store),
        ));

        self::assertEquals(
            new NotConfirmed(['ada']),
            $pipeline->run(new Request('a'), null, $run),
            'the scope answers the question, null: the run\'s yes is never asked',
        );
        self::assertSame(['ada'], $store->names);
        self::assertSame([], $run->asked());
        self::assertSame([], $reports, 'no progress: nothing deleted');
    }

    public function testAnsweringNamedByClassIsMadeWhenResolved(): void
    {
        $store = new Store(['ada']);
        $pipeline = Pipeline::for(Request::class)
            ->pipe(Pipeline::answering(ConfirmFromRequest::class, self::deleteRequested($store)));

        self::assertSame([ConfirmFromRequest::class], $pipeline->unresolved());
        self::assertSame(
            [ConfirmFromRequest::class],
            Pipeline::answering(
                ConfirmFromRequest::class,
                Pipeline::answering(ConfirmFromRequest::class, self::deleteRequested($store)),
            )->unresolved(),
            'a class named twice is listed once',
        );
        $made = [];
        $resolved = $pipeline->resolve(static function (string $class) use (&$made): object {
            $made[] = $class;

            return new $class();
        });
        self::assertSame([], $resolved->unresolved());
        self::assertEquals(new Deleted(['ada']), $resolved->run(new Request('a', ['ada'])));
        self::assertSame([ConfirmFromRequest::class], $made);
        self::assertSame(
            ConfirmFromRequest::class,
            $resolved->describe()->steps[0]->holds[0]->steps[0]->answers,
            'its label kept once made',
        );
    }

    public function testAnsweringThatBreaksIsABrokenPipe(): void
    {
        $store = new Store(['ada']);
        $throws = Pipeline::for(Request::class)->pipe(Pipeline::answering(
            static fn (Request $r): array => throw new RuntimeException('no session'),
            self::deleteRequested($store),
        ));
        $notAnswers = Pipeline::for(Request::class)->pipe(Pipeline::answering(
            /** @phpstan-ignore argument.type (what PHPStan refuses, checked at run time) */
            static fn (Request $r): array => ['yes'],
            self::deleteRequested($store),
        ));

        $broken = $throws->run(new Request('a', ['ada']));
        self::assertInstanceOf(BrokenPipe::class, $broken);
        self::assertSame('no session', $broken->exception->getMessage());
        $broken = $notAnswers->run(new Request('a', ['ada']));
        self::assertInstanceOf(BrokenPipe::class, $broken);
        self::assertStringContainsString('gave array, not a list of Answer', $broken->exception->getMessage());
        $given = [
            'a string' => static fn (Request $r): string => 'yes',
            'keyed answers' => static fn (Request $r): array
                => ['yes' => Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => true)],
        ];
        foreach ($given as $what => $answers) {
            /** @phpstan-ignore argument.type (what PHPStan refuses, checked at run time) */
            $broken = Pipeline::for(Request::class)->pipe(Pipeline::answering($answers, self::deleteRequested($store)))
                ->run(new Request('a', ['ada']));
            self::assertInstanceOf(BrokenPipe::class, $broken, $what);
            self::assertStringContainsString('not a list of Answer', $broken->exception->getMessage(), $what);
        }
        self::assertSame(['ada'], $store->names, 'the pipeline never ran');
    }

    public function testAnsweringIsGivenAnswersMakingNothingOrNamingNoClass(): void
    {
        $wrong = [Matches::class => 'has no __invoke()', 'no_such_function' => 'names no class'];
        foreach ($wrong as $given => $message) {
            try {
                /** @phpstan-ignore argument.type (what PHPStan refuses, checked at run time) */
                Pipeline::answering($given, Pipeline::for(Type::string()));
                self::fail("$given taken");
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testAnsweringIsDescribedAndExportedHoldingItsPipelineAndNamingItsAnswers(): void
    {
        $pipeline = Pipeline::for(Request::class, 'Endpoint')
            ->pipe(Pipeline::answering(ConfirmFromRequest::class, self::deleteRequested(new Store([]))))
            ->pipeError(static fn (NotConfirmed $e): string => 'ask again');

        $step = $pipeline->describe()->steps[0]->holds[0]->steps[0];
        self::assertSame(
            ['answering', ConfirmFromRequest::class, 'Delete what the request confirms'],
            [$step->kind, $step->answers, $step->holds[0]->name],
        );

        $document = PipelineExport::of($pipeline->describe());
        Documents::assertValid($document);
        $stage = $document['stages'][0];
        self::assertSame(
            ['answering', 'Delete what the request confirms', ConfirmFromRequest::class, 'Request'],
            [$stage['kind'], $stage['title'], $stage['answers'] ?? null, $stage['inputType']],
        );
        self::assertSame(
            [['Deleted'], ['NotConfirmed'], true],
            [$stage['value'], $stage['errors'], $stage['breaks']],
        );
        $held = $stage['pipeline'] ?? null;
        self::assertSame('Delete what the request confirms', is_array($held) ? $held['name'] ?? null : null);
        self::assertSame(['NotConfirmed' => '1'], (array) $stage['routes']);
    }
}
