<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Effects;

use PHPUnit\Framework\TestCase;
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

    /** @return \Generator<int, ConfirmDeletion|Progress, mixed, Deleted|NotConfirmed> */
    #[Effects]
    public function __invoke(Matches $matches): \Generator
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
    /** @return \Generator<int, ConfirmDeletion, mixed, Deleted> */
    public function __invoke(Matches $matches): \Generator
    {
        yield new ConfirmDeletion($matches->names);

        return new Deleted($matches->names);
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
        Pipeline::for(Type::string())->pipe(#[Effects] static function (string $s): \Generator {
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
            /** @return \Generator<int, Line|Waiting, mixed, int> */
            #[Effects] static function (string $prefix) use (&$closed): \Generator {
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
        self::assertSame('x', Pipeline::for(Type::string())->pipe(#[Effects] static function (string $s): \Generator {
            yield new Line($s);

            return $s;
        })->run('x', null, $stop));
    }

    public function testEffectsReachNestedPipelinesEachItemAndEveryConstruct(): void
    {
        $answers = self::yes();
        $item = Pipeline::for(Type::string())->pipe(#[Effects] static function (string $name): \Generator {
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
                /** @return \Generator<int, ConfirmDeletion, mixed, string> */
                #[Effects] static function (NotConfirmed $e): \Generator {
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
                throw new \RuntimeException('terminal gone');
            }
        };
        $result = self::deleteMatching(new Store(['ada']))->run(new Pattern('a'), null, $broken);
        self::assertInstanceOf(BrokenPipe::class, $result);
        self::assertSame(['terminal gone', DeleteMatches::class], [$result->exception->getMessage(), $result->step]);

        $noThrow = Pipeline::for(Type::string())->pipe(#[Effects] #[NoThrow] static function (string $s): \Generator {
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
        $notAnEffect = Pipeline::for(Type::string())->pipe(#[Effects] static function (string $s): \Generator {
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
                /** @return \Generator<int, string> */
                static function (array $names): \Generator {
                    yield from $names;
                },
            )
            ->pipe(Pipeline::each(Pipeline::for(Type::string())->pipe(strtoupper(...))));

        self::assertSame(['ADA', 'ALAN'], $names(['ada', 'alan']));
    }

    public function testAStepFailingForItsOwnReasonHasNoHint(): void
    {
        $effect = Pipeline::for(ConfirmDeletion::class)->pipe(static function (ConfirmDeletion $q): never {
            throw new \RuntimeException('store down');
        });
        $result = $effect(new ConfirmDeletion(['ada']));
        self::assertInstanceOf(BrokenPipe::class, $result, 'given an effect, but no TypeError');
        self::assertNull($result->hint);

        $value = Pipeline::for(Type::string())->pipe(static function (string $s): never {
            throw new \TypeError('its own');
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
        self::assertInstanceOf(\TypeError::class, $result->exception);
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
            /** @return \Generator<int, AskPassword|Line, mixed, string> */
            #[Effects] static function (string $user): \Generator {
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

            public function failed(StepDescription $step, \Throwable $exception): void
            {
            }

            public function effect(StepDescription $step, Effect $effect, mixed $answer): void
            {
                $this->told[] = (new \ReflectionClass($effect))->getShortName() . ' → ' . var_export($answer, true);
            }
        };
        self::deleteMatching(new Store(['ada']))->run(new Pattern('a'), $observer, self::yes());

        self::assertSame(['ConfirmDeletion → true', 'Progress → NULL'], $observer->told);
    }
}
