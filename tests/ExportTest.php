<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tkotosz\NoThrow\NoThrow;
use Tkotosz\Types\Type;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Description\TypedOutput;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Tests\Own\Invalid as OwnInvalid;

/** A pipeline as the viewer reads it (its JSON): both tracks worked out, each error routed. */
final class ExportTest extends TestCase
{
    public function testEachErrorIsRoutedToTheHandlerThatTakesIt(): void
    {
        $answerLong = Pipeline::for(Long::class, 'Answer too long')
            ->tee(static function (Long $e): void {
            }, 'Log it')
            ->pipe(static fn (Long $e): string => 'too long', 'Say so');
        $exported = self::json(Pipeline::for(Word::class, 'Check a word')
            ->pipe(new CheckLength())
            ->pipe(static fn (Word $w): string => $w->value, 'Read it')
            ->pipeError($answerLong)
            ->pipeError(static fn (Empty_ $e): string => 'empty', 'Answer empty')
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken')
            ->describe());
        $check = self::at($exported, 'stages', 0);
        $handler = self::at($exported, 'stages', 2);

        self::assertSame(['CheckLength', ['Long', 'Empty_']], [self::at($check, 'title'), self::at($check, 'errors')]);
        self::assertSame(
            [self::at($handler, 'id'), self::at($exported, 'stages', 3, 'id')],
            [self::at($check, 'routes', 'Long'), self::at($check, 'routes', 'Empty_')],
        );
        self::assertSame(['handler', ['Long']], [self::at($handler, 'kind'), self::at($handler, 'takes')]);
        // the handler is a pipeline: it gives what its pipeline gives, and holds it
        self::assertSame(['Answer too long', ['string']], [self::at($handler, 'title'), self::at($handler, 'value')]);
        self::assertSame(['Long', ['Log it', 'Say so']], [
            self::at($handler, 'pipeline', 'inputType'),
            array_map(
                static fn (mixed $stage): mixed => self::at($stage, 'title'),
                self::list($handler, 'pipeline', 'stages'),
            ),
        ]);
        self::assertSame(['string'], self::at($exported, 'value'));
        self::assertSame([], self::at($exported, 'errors'), 'every error is handled');
        self::assertSame(
            self::at($exported, 'stages', 4, 'id'),
            self::at($exported, 'throws'),
            'the last handler takes BrokenPipe',
        );
        // closures given a name show it; one without shows its types
        self::assertSame(
            ['Answer empty', 'BrokenPipe → string'],
            [self::at($exported, 'stages', 3, 'title'), self::at($exported, 'stages', 4, 'title')],
        );
        $detail = self::at($exported, 'stages', 4, 'detail');
        self::assertIsString($detail);
        self::assertStringStartsWith('closure at', $detail);
    }

    public function testChooseHoldsItsChoicesAndGivesNoneAccepted(): void
    {
        $short = Pipeline::for(Word::class, 'A short word')
            ->pipe(static fn (Word $w): Word|NotAccepted => strlen($w->value) > 3 ? new NotAccepted() : $w)
            ->pipe(static fn (Word $w): string => 'short');
        $long = Pipeline::for(Word::class, 'A long word')
            ->pipe(static fn (Word $w): Word|NotAccepted => strlen($w->value) <= 3 ? new NotAccepted() : $w)
            ->pipe(static fn (Word $w): string => 'long');
        $exported = self::json(Pipeline::for(Word::class, 'Words')
            ->pipe(Pipeline::choose($short, $long))
            ->pipeError(static fn (NoneAccepted $e): string => 'none', 'No such word')
            ->describe());
        $choose = self::at($exported, 'stages', 0);

        self::assertSame('choose', self::at($choose, 'kind'));
        self::assertSame(
            ['A short word', 'A long word'],
            array_map(static fn (mixed $c): mixed => self::at($c, 'name'), self::list($choose, 'choices')),
        );
        self::assertSame(
            ['NoneAccepted'],
            self::at($choose, 'errors'),
            'a choice not taking the input is not an error of choose',
        );
        self::assertSame(['NoneAccepted' => self::at($exported, 'stages', 1, 'id')], self::at($choose, 'routes'));
        self::assertSame(['string'], self::at($choose, 'value'));
    }

    public function testAnErrorTwoChoicesGiveIsOneErrorOfChooseAndReachesItsHandler(): void
    {
        // one choice gives Taken from a step, the other from a construct it holds
        $plain = Pipeline::for(Word::class, 'Plain')
            ->pipe(static fn (Word $w): Word|NotAccepted => $w->value === 'a' ? $w : new NotAccepted())
            ->pipe(static fn (Word $w): string|Taken => $w->value === 'taken' ? new Taken() : $w->value);
        $nested = Pipeline::for(Word::class, 'Nested')
            ->pipe(static fn (Word $w): Word|NotAccepted => $w->value === '' ? new NotAccepted() : $w)
            ->pipe(Pipeline::all([
                'word' => Pipeline::for(Word::class)->pipe(
                    static fn (Word $w): string|Taken => $w->value === 'taken' ? new Taken() : $w->value,
                ),
            ]))
            ->pipe(static fn (array $all): string => $all['word']);
        $exported = self::json(Pipeline::for(Word::class, 'Words')
            ->pipe(Pipeline::choose($plain, $nested))
            ->pipeError(static fn (Taken $e): string => 'taken', 'Taken')
            ->pipeError(static fn (NoneAccepted $e): string => 'none', 'No such word')
            ->describe());
        $choose = self::at($exported, 'stages', 0);

        self::assertSame(['Taken', 'NoneAccepted'], self::at($choose, 'errors'));
        self::assertSame(
            [
                'Taken' => self::at($exported, 'stages', 1, 'id'),
                'NoneAccepted' => self::at($exported, 'stages', 2, 'id'),
            ],
            self::at($choose, 'routes'),
        );
    }

    public function testValidateAllGivesItsPartsByNameAndOneInvalid(): void
    {
        $exported = self::json(Pipeline::for(Word::class, 'Check a word')
            ->pipe(Pipeline::validateAll([
                'length' => Pipeline::for(Word::class)->pipe(
                    static fn (Word $w): int|Long => strlen($w->value) > 10 ? new Long() : strlen($w->value),
                ),
                'upper' => Pipeline::for(Word::class)->pipe(
                    static fn (Word $w): string|Empty_ => $w->value === '' ? new Empty_() : strtoupper($w->value),
                ),
            ]))
            ->pipe(static fn (array $word): string => "{$word['upper']} ({$word['length']})", 'Describe it')
            ->describe());
        $validate = self::at($exported, 'stages', 0);

        self::assertSame('validateAll', self::at($validate, 'kind'));
        self::assertSame(
            ['length', 'upper'],
            array_map(static fn (mixed $p): mixed => self::at($p, 'name'), self::list($validate, 'parts')),
        );
        self::assertSame(['Invalid'], self::at($validate, 'errors'), "the parts' errors come together");
        self::assertSame(['array{length: int, upper: string}'], self::at($validate, 'value'), 'the values by name');
        self::assertSame(
            ['Describe it', ['string']],
            [self::at($exported, 'stages', 1, 'title'), self::at($exported, 'stages', 1, 'value')],
            'the next step takes them',
        );
    }

    public function testANestedPipelineHoldsItsStagesAndATeePassesItsValueOn(): void
    {
        $describe = Pipeline::for(Type::listOf(Word::class), 'Describe every word')
            ->pipe(
                /**
                 * @param list<Word> $words
                 * @return list<Word>
                 */
                static function (array $words): array {
                    usort($words, static fn (Word $a, Word $b): int => $a->value <=> $b->value);

                    return $words;
                },
                'Sort them',
            )
            ->pipe(Pipeline::each(
                Pipeline::for(Word::class, 'Describe a word')->pipe(static fn (Word $w): string => "a word: $w->value"),
            ));
        $exported = self::json(Pipeline::for(Type::listOf(Word::class), 'List words')
            ->pipe($describe)
            ->tee(static function (array $lines): void {
            }, 'Log them')
            ->describe());
        $nested = self::at($exported, 'stages', 0);
        $each = self::at($nested, 'pipeline', 'stages', 1);

        self::assertSame(
            ['pipeline', 'Describe every word', ['list<string>']],
            [self::at($nested, 'kind'), self::at($nested, 'title'), self::at($nested, 'value')],
        );
        self::assertSame(
            ['each', 'iterable<Word>', 'Describe a word'],
            [self::at($each, 'kind'), self::at($each, 'inputType'), self::at($each, 'pipeline', 'name')],
        );
        self::assertSame(
            ['tee', ['list<string>']],
            [self::at($exported, 'stages', 1, 'kind'), self::at($exported, 'stages', 1, 'value')],
            'a tee passes on its value',
        );
    }

    public function testValidateEachCollectsAndEachStops(): void
    {
        $exported = self::json(Pipeline::for(Type::listOf(Word::class), 'Import words')
            ->pipe(Pipeline::validateEach(Pipeline::for(Word::class, 'Check a word')->pipe(new CheckLength())))
            ->pipe(Pipeline::each(
                Pipeline::for(Word::class, 'Save a word')->pipe(
                    static fn (Word $w): string|Taken => $w->value === 'ada' ? new Taken() : $w->value,
                ),
            ))
            ->describe());

        // every word checked (the problems collected), then each saved, the first taken one stopping it
        self::assertSame(['validateEach', 'iterable<Word>', ['list<Word>'], ['Invalid']], [
            self::at($exported, 'stages', 0, 'kind'),
            self::at($exported, 'stages', 0, 'inputType'),
            self::at($exported, 'stages', 0, 'value'),
            self::at($exported, 'stages', 0, 'errors'),
        ]);
        self::assertSame(
            ['each', ['list<string>'], ['Taken']],
            [
                self::at($exported, 'stages', 1, 'kind'),
                self::at($exported, 'stages', 1, 'value'),
                self::at($exported, 'stages', 1, 'errors'),
            ],
        );
    }

    public function testAllGivesItsPartsValuesByName(): void
    {
        $find = static fn (string $name): Pipeline => Pipeline::for(Word::class, $name)->pipe(
            static fn (Word $w): Word|Taken => $w->value === 'ada' ? new Taken() : $w,
        );
        $exported = self::json(Pipeline::for(Word::class, 'Compare')
            ->pipe(Pipeline::all(['first' => $find('Find the first'), 'second' => $find('Find the second')]))
            ->pipe(static fn (array $words): bool => $words['first'] == $words['second'], 'Compare them')
            ->describe());
        $all = self::at($exported, 'stages', 0);

        self::assertSame(
            ['all', ['first', 'second'], ['array{first: Word, second: Word}'], ['Taken'], 'Compare them'],
            [
                self::at($all, 'kind'),
                array_map(static fn (mixed $part): mixed => self::at($part, 'name'), self::list($all, 'parts')),
                self::at($all, 'value'),
                self::at($all, 'errors'),
                self::at($exported, 'stages', 1, 'title'),
            ],
        );
    }

    public function testAllMadeIntoAClassGivesTheClassAndCanBreak(): void
    {
        $find = static fn (string $name): Pipeline => Pipeline::for(Word::class, $name)->pipe(
            #[NoThrow] static function (Word $w): Word|Taken {
                return $w->value === 'ada' ? new Taken() : $w;
            },
        );
        $parts = ['first' => $find('Find the first'), 'second' => $find('Find the second')];
        $made = self::at(self::json(Pipeline::for(Word::class, 'Pair')
            ->pipe(Pipeline::all($parts, into: WordPair::class))
            ->describe()), 'stages', 0);
        $byName = self::at(self::json(Pipeline::for(Word::class, 'Pair')
            ->pipe(Pipeline::validateAll($parts))
            ->describe()), 'stages', 0);

        self::assertSame([['WordPair'], true], [self::at($made, 'value'), self::at($made, 'breaks')]);
        self::assertSame(
            [['array{first: Word, second: Word}'], false],
            [self::at($byName, 'value'), self::at($byName, 'breaks')],
            'without into: the values by name, and only what the parts break',
        );
    }

    public function testExceptionsAreTracedToWhereTheyCanHappen(): void
    {
        // a handler pipeline: its log's failure is a domain error, answered inside it
        $answerLong = Pipeline::for(Long::class, 'Answer too long')
            ->tee(#[NoThrow] static fn (Long $e): ?Empty_ => null, 'Log it')
            ->pipe(#[NoThrow] static fn (Long $e): string => 'too long', 'Say so')
            ->pipeError(#[NoThrow] static fn (Empty_ $e): string => 'too long, not logged', 'Answer without the log');
        $exported = self::json(Pipeline::for(Word::class, 'Check a word')
            ->pipe(#[NoThrow] static fn (Word $w): Word => $w, 'Keep it')
            ->pipe(new CheckLength())
            ->pipe(Pipeline::validateAll([
                'length' => Pipeline::for(Word::class)->pipe(#[NoThrow] static function (Word $w): int {
                    return strlen($w->value);
                }),
            ]))
            ->pipe(#[NoThrow] static fn (array $p): string => 'checked', 'Say so')
            ->pipeError($answerLong)
            ->pipeError(#[NoThrow] static fn (Empty_ $e): string => 'empty', 'Answer empty')
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken', 'Answer broken')
            ->describe());
        $breaks = static fn (mixed $stage): array => [self::at($stage, 'title'), self::at($stage, 'breaks')];

        // a callable marked NoThrow gives no BrokenPipe, one that is not does
        self::assertSame([
            ['Keep it', false],
            ['CheckLength', true],
            ['validate all', false],
            ['Say so', false],
            ['Answer too long', false],
            ['Answer empty', false],
            ['Answer broken', false],
        ], array_map($breaks, self::list($exported, 'stages')));
        self::assertSame(['Empty_'], self::at($exported, 'stages', 4, 'pipeline', 'stages', 0, 'errors'));
        self::assertSame([], self::at($exported, 'stages', 4, 'errors'));
        // every BrokenPipe taken, by a handler that throws nothing
        self::assertFalse(self::at($exported, 'broken'));
    }

    public function testAnUnmarkedHandlerGivesABrokenPipeLikeAStep(): void
    {
        $exported = self::json(Pipeline::for(Word::class, 'Outer')
            ->pipe(Pipeline::for(Word::class, 'Inner')
                ->pipe(static fn (Word $w): string|Long => strlen($w->value) > 10 ? new Long() : $w->value)
                ->pipeError(static fn (Long $e): string => 'long'))
            ->pipeError(static fn (BrokenPipe $e): string => 'broken')
            ->describe());

        // the inner handler may break: the nested pipeline does; the outer handler takes it, and may break itself
        self::assertTrue(self::at($exported, 'stages', 0, 'pipeline', 'stages', 1, 'breaks'));
        self::assertTrue(self::at($exported, 'stages', 0, 'breaks'));
        self::assertSame(
            ['BrokenPipe → string', true],
            [self::at($exported, 'stages', 1, 'title'), self::at($exported, 'stages', 1, 'breaks')],
        );
        self::assertTrue(self::at($exported, 'broken'), 'a BrokenPipe of the last handler is left');
    }

    public function testANestedPipelineEndingWithADomainErrorGivesItOnTheErrorTrack(): void
    {
        $logAndKeep = Pipeline::for(Long::class, 'Log and keep')->tee(static function (Long $e): void {
        });
        $exported = self::json(Pipeline::for(Word::class, 'Check')
            ->pipe(static fn (Word $w): Word|Long => strlen($w->value) > 10 ? new Long() : $w)
            ->pipeError($logAndKeep)
            ->pipe(static fn (Word $w): string => $w->value)
            ->describe());

        // the handler gives back the error it took: it stays an error, and leaves the pipeline
        self::assertSame(
            ['handler', [], ['Long']],
            [
                self::at($exported, 'stages', 1, 'kind'),
                self::at($exported, 'stages', 1, 'value'),
                self::at($exported, 'stages', 1, 'errors'),
            ],
        );
        self::assertSame(['Long' => 'out'], self::at($exported, 'stages', 1, 'routes'));
        self::assertSame([['string'], ['Long']], [self::at($exported, 'value'), self::at($exported, 'errors')]);

        // the same, nested as a step: within a handler pipeline, where the value is the error
        $step = self::json(Pipeline::for(Long::class, 'Answer')->pipe($logAndKeep)->describe());
        self::assertSame(
            ['pipeline', [], ['Long']],
            [
                self::at($step, 'stages', 0, 'kind'),
                self::at($step, 'stages', 0, 'value'),
                self::at($step, 'stages', 0, 'errors'),
            ],
        );

        // and as a choice of a construct used as a step, drawn as the construct itself
        $chosen = self::json(Pipeline::for(Long::class, 'Answer')->pipe(Pipeline::choose($logAndKeep))->describe());
        self::assertSame(
            ['choose', [], ['NoneAccepted', 'Long']],
            [
                self::at($chosen, 'stages', 0, 'kind'),
                self::at($chosen, 'stages', 0, 'value'),
                self::at($chosen, 'stages', 0, 'errors'),
            ],
        );
    }

    public function testAPipelineAsATeeIsHeldByTheTee(): void
    {
        $notify = Pipeline::for(Word::class, 'Notify')->pipe(
            static fn (Word $w): string|Long => strlen($w->value) > 10 ? new Long() : "mail: $w->value",
        );
        $exported = self::json(Pipeline::for(Word::class, 'Greet')
            ->tee($notify)
            ->pipe(static fn (Word $w): string => "hi $w->value")
            ->describe());

        // the tee passes its own value on; the errors its pipeline can end with go on the error track
        self::assertSame(['tee', 'Notify', ['Word'], ['Long']], [
            self::at($exported, 'stages', 0, 'kind'),
            self::at($exported, 'stages', 0, 'title'),
            self::at($exported, 'stages', 0, 'value'),
            self::at($exported, 'stages', 0, 'errors'),
        ]);
        self::assertSame(
            ['Notify', ['string']],
            [
                self::at($exported, 'stages', 0, 'pipeline', 'name'),
                self::at($exported, 'stages', 0, 'pipeline', 'value'),
            ],
        );
        self::assertTrue(self::at($exported, 'stages', 0, 'breaks'), 'a BrokenPipe can leave the pipeline it holds');
    }

    public function testErrorsNoHandlerTakesLeaveThePipeline(): void
    {
        $exported = self::json(Pipeline::for(Word::class, 'Short word')
            ->pipe(static fn (Word $w): string|Empty_ => $w->value === '' ? new Empty_() : $w->value)
            ->pipeError(static fn (Long $e): string => 'long')
            ->describe());

        self::assertSame(['Empty_'], self::at($exported, 'errors'));
        self::assertSame(['Empty_' => 'out'], self::at($exported, 'stages', 0, 'routes'));
        self::assertSame(
            'Word → Empty_|string',
            self::at($exported, 'stages', 0, 'title'),
            'a closure is shown by its types',
        );
        self::assertNull(self::at($exported, 'throws'));
    }

    public function testAConstructUsedAsAStepIsTheConstructItself(): void
    {
        $exported = self::json(Pipeline::for(Word::class, 'Both')
            ->pipe(Pipeline::all([
                'first' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value),
                'second' => Pipeline::for(Word::class)->pipe(
                    static fn (Word $w): string|Long => strlen($w->value) > 10 ? new Long() : $w->value,
                ),
            ]))
            ->describe());

        self::assertCount(1, self::list($exported, 'stages'));
        self::assertSame(
            ['all', ['Long']],
            [self::at($exported, 'stages', 0, 'kind'), self::at($exported, 'stages', 0, 'errors')],
        );
        // only a step holding a construct alone is the construct: a tee holding one stays a tee, and
        // a pipeline starting with one and going on stays a pipeline
        $words = Pipeline::each(Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value));
        $tee = self::json(Pipeline::for(Type::listOf(Word::class))->tee($words)->describe());
        $longer = self::json(Pipeline::for(Type::listOf(Word::class))
            ->pipe($words->pipe(static fn (array $values): int => count($values)))
            ->describe());
        self::assertSame(
            ['tee', 'pipeline'],
            [self::at($tee, 'stages', 0, 'kind'), self::at($longer, 'stages', 0, 'kind')],
        );
    }

    public function testAPipelineTakingAnyTypeShowsItWithShortClassNames(): void
    {
        $count = self::json(Pipeline::for(Type::listOf(Word::class))
            ->pipe(static fn (array $words): int => count($words))
            ->describe());
        $check = self::json(Pipeline::for(Type::string(), 'Check')
            ->pipe(static fn (string $s): string|Long => strlen($s) > 10 ? new Long() : $s)
            ->describe());

        self::assertSame(
            ['list<Word>', 'list<Word>', ['int']],
            [self::at($count, 'name'), self::at($count, 'inputType'), self::at($count, 'value')],
        );
        self::assertSame(
            ['Check', 'string', ['string'], ['Long']],
            [
                self::at($check, 'name'),
                self::at($check, 'inputType'),
                self::at($check, 'value'),
                self::at($check, 'errors'),
            ],
        );
    }

    public function testTheDocumentSaysWhatItIsAndWhichVersion(): void
    {
        $check = static fn (string $name): Pipeline => Pipeline::for(Word::class, $name)->pipe(new CheckLength());
        $exported = PipelineExport::of($check('Check')->describe());

        self::assertSame(['turnout.pipeline/1', 'Check'], [$exported['format'], $exported['name']]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $exported['version']);
        self::assertSame(
            $exported['version'],
            PipelineExport::of($check('Check')->describe())['version'],
            'the same pipeline, the same version',
        );
        self::assertNotSame(
            $exported['version'],
            PipelineExport::of($check('Check')->pipe(static fn (Word $w): string => $w->value)->describe())['version'],
            'a step more, another version',
        );
        self::assertNotSame(
            $exported['version'],
            PipelineExport::of($check('Check a word')->describe())['version'],
            'another name, another version',
        );
    }

    public function testAStageIsNamedByItsPosition(): void
    {
        $exported = self::json(Pipeline::for(Word::class, 'Words')
            ->pipe(new CheckLength())
            ->pipe(Pipeline::validateAll([
                'length' => Pipeline::for(Word::class)->pipe(static fn (Word $w): int => strlen($w->value)),
                'upper' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string => strtoupper($w->value)),
            ]))
            ->pipe(static fn (array $word): string => $word['upper'])
            ->pipeError(Pipeline::for(Long::class, 'Answer too long')->pipe(static fn (Long $e): string => 'too long'))
            ->describe());
        $chosen = self::json(Pipeline::for(Word::class, 'Chosen')
            ->pipe(Pipeline::choose(
                Pipeline::for(Word::class)->pipe(
                    static fn (Word $w): Word|NotAccepted => $w->value === 'only' ? $w : new NotAccepted(),
                ),
                Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value),
            ))
            ->describe());

        self::assertSame(
            ['0', '1', '2', '3'],
            array_map(static fn (mixed $stage): mixed => self::at($stage, 'id'), self::list($exported, 'stages')),
        );
        // inside a construct used as a step (shown as the construct, under the step's id): a part by its name
        self::assertSame(
            ['1.length.0', '1.upper.0'],
            [
                self::at($exported, 'stages', 1, 'parts', 0, 'stages', 0, 'id'),
                self::at($exported, 'stages', 1, 'parts', 1, 'stages', 0, 'id'),
            ],
        );
        // inside a handler that is a pipeline; inside a choice by its index
        self::assertSame(
            ['3.0.0', '0.1.0'],
            [
                self::at($exported, 'stages', 3, 'pipeline', 'stages', 0, 'id'),
                self::at($chosen, 'stages', 0, 'choices', 1, 'stages', 0, 'id'),
            ],
        );
    }

    public function testAPartsNameIsEncodedInIdsDotsToo(): void
    {
        $exported = self::json(Pipeline::for(Word::class, 'Parts')
            ->pipe(Pipeline::all([
                'a.b' => Pipeline::for(Word::class)->pipe(static fn (Word $w): int => strlen($w->value)),
                'c d' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value),
            ]))
            ->describe());

        self::assertSame(
            ['0.a%2Eb.0', '0.c%20d.0'],
            [
                self::at($exported, 'stages', 0, 'parts', 0, 'stages', 0, 'id'),
                self::at($exported, 'stages', 0, 'parts', 1, 'stages', 0, 'id'),
            ],
        );
    }

    public function testAnObjectStepIsTitledByTheNameItGivesItselfUnlessNamed(): void
    {
        $route = new class {
            public function __invoke(Word $w): Word
            {
                return $w;
            }

            public function __toString(): string
            {
                return 'GET /words/{word}';
            }
        };
        $exported = self::json(Pipeline::for(Word::class, 'Named')
            ->pipe($route)
            ->pipe($route, 'Read the word')
            ->tee($route)
            ->pipe(new CheckLength())
            ->describe());

        self::assertSame(
            ['GET /words/{word}', 'Read the word', 'GET /words/{word}', 'CheckLength'],
            array_map(static fn (mixed $stage): mixed => self::at($stage, 'title'), self::list($exported, 'stages')),
        );
    }

    public function testRoutesAreAnObjectInJson(): void
    {
        $json = json_encode(
            PipelineExport::of(Pipeline::for(Word::class, 'Plain')
                ->pipe(static fn (Word $w): string => $w->value)
                ->describe()),
            JSON_THROW_ON_ERROR,
        );

        self::assertStringContainsString('"routes":{}', $json);
    }

    public function testAStageSaysWhereItIsWrittenRelativeToTheRootGiven(): void
    {
        $pipeline = Pipeline::for(Word::class, 'Check a word')
            ->pipe(new CheckLength())
            ->pipe(Pipeline::for(Word::class, 'Nested')->pipe(static fn (Word $w): string => $w->value, 'Read it'))
            ->describe();
        $line = (new ReflectionMethod(CheckLength::class, '__invoke'))->getStartLine();
        $file = (string) (new ReflectionClass(CheckLength::class))->getFileName();
        $root = dirname(__DIR__);
        $inRoot = PipelineExport::of($pipeline, $root);
        Documents::assertValid($inRoot);

        self::assertSame(
            [substr($file, strlen($root) + 1), $line],
            [self::at($inRoot, 'stages', 0, 'file'), self::at($inRoot, 'stages', 0, 'line')],
        );
        self::assertSame(
            'tests/ExportTest.php',
            self::at($inRoot, 'stages', 1, 'pipeline', 'stages', 0, 'file'),
            'a closure, nested',
        );
        self::assertArrayNotHasKey(
            'file',
            (array) self::at($inRoot, 'stages', 1),
            'a pipeline given as an object: no class wrote it',
        );
        // with no root: the file's name only; outside the root (and its installed packages): no
        // file, rather than a name a link would not find; never a path from the machine's root
        self::assertSame(basename($file), self::at(PipelineExport::of($pipeline), 'stages', 0, 'file'));
        self::assertArrayNotHasKey(
            'file',
            (array) self::at(PipelineExport::of($pipeline, '/somewhere/else'), 'stages', 0),
        );
        self::assertArrayNotHasKey(
            'line',
            (array) self::at(PipelineExport::of($pipeline, '/somewhere/else'), 'stages', 0),
        );
        self::assertStringNotContainsString(
            $root,
            (string) json_encode([$inRoot, PipelineExport::of($pipeline)], JSON_UNESCAPED_SLASHES),
        );
    }

    public function testAPipelineAClassMadeSaysWhichAndWhere(): void
    {
        $document = PipelineExport::of(
            Pipeline::for(Word::class, 'Words')
                ->pipe(Pipeline::choose(new ShortWord(), ShortWord::class))
                ->resolve(static fn (string $class): object => new $class())
                ->describe(),
            dirname(__DIR__),
        );
        Documents::assertValid($document);
        $line = (new ReflectionMethod(ShortWord::class, '__invoke'))->getStartLine();

        foreach ([0, 1] as $choice) {
            self::assertSame([ShortWord::class, 'tests/ShortWord.php', $line], [
                self::at($document, 'stages', 0, 'choices', $choice, 'madeBy'),
                self::at($document, 'stages', 0, 'choices', $choice, 'file'),
                self::at($document, 'stages', 0, 'choices', $choice, 'line'),
            ], 'an object, a class named');
        }
        self::assertArrayNotHasKey('madeBy', $document, 'a pipeline built here: no class made it');
    }

    public function testAConstructSaysWhereItIsWrittenAndTakesTheNameItIsGiven(): void
    {
        $line = __LINE__ + 1;
        $choose = Pipeline::choose(new ShortWord(), new ShortWord());
        $root = dirname(__DIR__);
        $plain = PipelineExport::of(Pipeline::for(Word::class)->pipe($choose)->describe(), $root);
        Documents::assertValid($plain);

        self::assertSame(
            ['choose', 'choose', 'tests/ExportTest.php', $line],
            [
                self::at($plain, 'stages', 0, 'kind'),
                self::at($plain, 'stages', 0, 'title'),
                self::at($plain, 'stages', 0, 'file'),
                self::at($plain, 'stages', 0, 'line'),
            ],
        );
        self::assertSame(
            'Endpoints',
            self::at(
                PipelineExport::of(Pipeline::for(Word::class)->pipe($choose, 'Endpoints')->describe()),
                'stages',
                0,
                'title',
            ),
            'named by pipe()',
        );
        self::assertSame(
            'Short ones',
            self::at(
                PipelineExport::of(Pipeline::for(Word::class)->pipe($choose->named('Short ones'))->describe()),
                'stages',
                0,
                'title',
            ),
            'named by named()',
        );
        self::assertSame(
            'choose',
            self::at(
                PipelineExport::of(Pipeline::for(Word::class)->pipe($choose, 'Endpoints')->describe()),
                'stages',
                0,
                'kind',
            ),
            'still the construct, not a pipeline holding it',
        );
    }

    public function testAFileOfAPackageInstalledThroughASymlinkIsWhereTheProjectHasIt(): void
    {
        // a project whose vendor/tkotosz/turnout-pipeline is a symlink to this repository (a path repository)
        $project = sys_get_temp_dir() . '/turnout-export-' . bin2hex(random_bytes(4));
        mkdir("$project/vendor/composer", 0o777, true);
        mkdir("$project/vendor/tkotosz");
        symlink(dirname(__DIR__), "$project/vendor/tkotosz/turnout-pipeline");
        file_put_contents(
            "$project/vendor/composer/installed.json",
            (string) json_encode(['packages' => [[
                'name' => 'tkotosz/turnout-pipeline',
                'install-path' => '../tkotosz/turnout-pipeline',
            ]]]),
        );
        try {
            $document = PipelineExport::of(Pipeline::for(Word::class)->pipe(new CheckLength())->describe(), $project);
            Documents::assertValid($document);

            self::assertSame(
                'vendor/tkotosz/turnout-pipeline/tests/CheckLength.php',
                self::at($document, 'stages', 0, 'file'),
            );
            self::assertSame(
                'vendor/tkotosz/turnout-pipeline/tests/Word.php',
                self::at($document, 'types', 'Word', 'file'),
            );
        } finally {
            exec('rm -rf ' . escapeshellarg($project));
        }
    }

    public function testTheTypesSayWhatTheTypeNamesStandFor(): void
    {
        $document = PipelineExport::of(
            Pipeline::for(Word::class)->pipe(Pipeline::choose(new ShortWord()))->describe(),
            dirname(__DIR__),
        );
        Documents::assertValid($document);

        self::assertSame(
            [
                'name' => Word::class,
                'kind' => 'class',
                'file' => 'tests/Word.php',
                'line' => 7,
                'fields' => [['name' => 'value', 'type' => 'string']],
            ],
            self::at($document, 'types', 'Word'),
        );
        self::assertSame(NotAccepted::class, self::at($document, 'types', 'NotAccepted', 'name'));
        self::assertSame(
            'What a guard step returns when a pipeline does not take its input: '
            . '`Pipeline::choose()` tries the next one.',
            self::at($document, 'types', 'NotAccepted', 'summary'),
            'the first sentence of its doc comment',
        );
        self::assertArrayHasKey('NoneAccepted', (array) self::at($document, 'types'));
        $version = PipelineExport::of(
            Pipeline::for(Word::class)->pipe(Pipeline::choose(new ShortWord()))->describe(),
        )['version'];
        self::assertSame($version, $document['version'], 'the types are not part of the version');
    }

    public function testWhereStagesAreWrittenIsNotPartOfTheVersion(): void
    {
        $pipeline = Pipeline::for(Word::class, 'Check a word')->pipe(new CheckLength())->describe();
        $moved = new PipelineDescription($pipeline->name, $pipeline->inputType, array_map(
            static fn ($step) => new StepDescription(
                $step->kind,
                $step->label,
                $step->inputType,
                $step->outputType,
                $step->holds,
                $step->noThrow,
                $step->name,
                '/elsewhere/CheckLength.php',
                99,
            ),
            $pipeline->steps,
        ));

        self::assertSame(PipelineExport::of($pipeline)['version'], PipelineExport::of($moved, '/elsewhere')['version']);
        self::assertSame(
            PipelineExport::of($pipeline)['version'],
            PipelineExport::of($pipeline, dirname(__DIR__))['version'],
        );
    }

    public function testAStepSayingWhatItGivesIsTypedSo(): void
    {
        $step = new class implements TypedOutput {
            /** @return array<string, string> */
            public function __invoke(Word $word): array
            {
                return ['word' => $word->value];
            }

            public function outputType(): string
            {
                return 'array{word: non-empty-string}';
            }
        };

        self::assertSame(
            ['array{word: non-empty-string}'],
            self::at(self::json(Pipeline::for(Word::class, 'Typed')->pipe($step)->describe()), 'stages', 0, 'value'),
        );
    }

    public function testAGenericStepsTemplatesAreBoundByWhatItIsGiven(): void
    {
        $guard = new class {
            /**
             * @template T
             * @param T $in
             * @return T|Taken
             */
            public function __invoke(mixed $in): mixed
            {
                return $in;
            }
        };
        $box = new class {
            /**
             * @template T of object
             * @param T $in
             * @return Box<T>
             */
            public function __invoke(object $in): Box
            {
                return new Box($in);
            }
        };
        $open = new class {
            /**
             * @template TContent
             * @param Box<TContent> $box
             * @return list<TContent>
             */
            public function __invoke(Box $box): array
            {
                return [$box->content];
            }
        };

        $stages = self::list(
            self::json(Pipeline::for(Word::class, 'Generic')->pipe($guard)->pipe($box)->pipe($open)->describe()),
            'stages',
        );

        self::assertSame(
            ['Word', ['Word'], ['Taken']],
            [self::at($stages, 0, 'inputType'), self::at($stages, 0, 'value'), self::at($stages, 0, 'errors')],
        );
        self::assertSame(['Word', ['Box<Word>']], [self::at($stages, 1, 'inputType'), self::at($stages, 1, 'value')]);
        self::assertSame(
            ['Box<Word>', ['list<Word>']],
            [self::at($stages, 2, 'inputType'), self::at($stages, 2, 'value')],
        );
    }

    public function testATemplateBoundToAUnionGivesEachOfItsTypesAndOneUnboundStaysAsWritten(): void
    {
        $guard = new class {
            /**
             * @template T
             * @param T $in
             * @return T|Taken
             */
            public function __invoke(mixed $in): mixed
            {
                return $in;
            }
        };
        $either = static fn (Word $word): Word|Box => strlen($word->value) > 3 ? $word : new Box($word);
        $unbound = new class {
            /**
             * @template TContent
             * @param Box<TContent>|Word $box
             * @return list<TContent>
             */
            public function __invoke(Box|Word $box): array
            {
                return [];
            }
        };

        $stages = self::list(
            self::json(Pipeline::for(Word::class, 'Union')->pipe($either)->pipe($guard)->pipe($unbound)->describe()),
            'stages',
        );

        self::assertSame(
            ['Word|Box', ['Word', 'Box']],
            [self::at($stages, 1, 'inputType'), self::at($stages, 1, 'value')],
        );
        self::assertSame(
            ['list<TContent>'],
            self::at($stages, 2, 'value'),
            'a Word or a Box with no type argument binds nothing',
        );
    }

    /** The pipeline as the viewer gets it: its JSON, read back; valid by its schema. */
    public function testAPipelineHeldIsTitledByTheNameGivenAndItsStagesAreInsideTheHolder(): void
    {
        $check = Pipeline::for(Word::class, 'Check')->pipe(new CheckLength());
        $answer = Pipeline::for(Long::class, 'Answer')
            ->pipe(static fn (Long $e): Word => new Word('long'))
            ->pipe(new CheckLength());
        $held = static fn (?string $name): array => self::list(self::json(Pipeline::for(Word::class)
            ->tee($check, $name)
            ->pipe($check, $name)
            ->pipeError($answer, $name)
            ->pipe(Pipeline::choose($check), $name)
            ->describe()), 'stages');

        $named = $held('Given');
        self::assertSame(
            ['Given', 'Given', 'Given', 'Given'],
            array_map(static fn (mixed $stage): mixed => self::at($stage, 'title'), $named),
        );
        self::assertSame(
            ['Check', 'Check', 'Answer', 'choose'],
            array_map(static fn (mixed $stage): mixed => self::at($stage, 'title'), $held(null)),
        );
        self::assertSame(
            ['0.0.0', '1.0.0', '2.0.0'],
            [
                self::at($named, 0, 'pipeline', 'stages', 0, 'id'),
                self::at($named, 1, 'pipeline', 'stages', 0, 'id'),
                self::at($named, 2, 'pipeline', 'stages', 0, 'id'),
            ],
        );
        // the errors leaving the pipeline held leave the stage holding it
        // (a BrokenPipe is not among them: `broken` says it can leave)
        self::assertSame(
            [['Long', 'Empty_'], ['Long', 'Empty_'], ['Long', 'Empty_']],
            [self::at($named, 0, 'errors'), self::at($named, 1, 'errors'), self::at($named, 2, 'errors')],
        );
        self::assertSame(
            [true, true, true],
            [self::at($named, 0, 'breaks'), self::at($named, 1, 'breaks'), self::at($named, 2, 'breaks')],
        );
        self::assertSame(['Word'], self::at($named, 2, 'value'), 'a handler pipeline gives its value');
    }

    public function testConstructsAreTitledByWhatTheyDoAndGiveTheErrorsOfEveryChoiceAndPart(): void
    {
        $check = Pipeline::for(Word::class, 'Check')->pipe(new CheckLength());
        $taken = Pipeline::for(Word::class, 'Taken')->pipe(
            static fn (Word $w): Word|Taken => $w->value === 'ada' ? new Taken() : $w,
        );
        $first = static fn (Pipeline $p): mixed => self::at(self::json($p->describe()), 'stages', 0);

        self::assertSame(['each Check', 'validate each Check', 'all', 'validate all'], [
            self::at($first(Pipeline::each($check)), 'title'),
            self::at($first(Pipeline::validateEach($check)), 'title'),
            self::at($first(Pipeline::all(['check' => $check])), 'title'),
            self::at($first(Pipeline::validateAll(['check' => $check])), 'title'),
        ]);
        self::assertSame(
            ['Long', 'Empty_', 'Taken', 'NoneAccepted'],
            self::at($first(Pipeline::choose($check, $taken)), 'errors'),
        );
        self::assertSame(
            ['Long', 'Empty_', 'Taken'],
            self::at($first(Pipeline::all(['check' => $check, 'taken' => $taken])), 'errors'),
        );
    }

    public function testTheLibrarysErrorsLeavingAHeldPipelineGoToTheHandlerTakingThem(): void
    {
        $guard = Pipeline::for(Word::class)->pipe(#[NoThrow] static function (Word $w): Word|NotAccepted {
            return $w->value === '' ? new NotAccepted() : $w;
        });
        $inner = Pipeline::for(Word::class, 'Inner')
            ->pipe(Pipeline::choose($guard))
            ->pipe(Pipeline::validateAll(['word' => Pipeline::for(Word::class)->pipe(new CheckLength())]))
            ->pipe(
                static fn (array $parts): Word|OwnInvalid => $parts['word']->value === ''
                    ? new OwnInvalid()
                    : $parts['word'],
            );
        $exported = self::json(Pipeline::for(Word::class)
            ->pipe($inner)
            ->pipeError(#[NoThrow] static function (NoneAccepted $e): string {
                return 'none';
            })
            ->pipeError(#[NoThrow] static function (Invalid $e): string {
                return 'invalid';
            })
            ->pipeError(#[NoThrow] static function (OwnInvalid $e): string {
                return 'own';
            })
            ->pipeError(#[NoThrow] static function (BrokenPipe $e): string {
                return 'broken';
            })
            ->describe());

        // errors are routed by short name: the application's own Invalid is the one meant, not the
        // library's (a BrokenPipe is not routed: `throws` names its handler)
        self::assertSame(['NoneAccepted' => '1', 'Invalid' => '3'], (array) self::at($exported, 'stages', 0, 'routes'));
        self::assertSame('4', self::at($exported, 'throws'));
    }

    public function testAHandlerAddsItsValueToTheTrackAndOneTakingAnythingTakesEveryDomainError(): void
    {
        $exported = self::json(Pipeline::for(Word::class)
            ->pipe(static fn (Word $w): int|string|Long => match (true) {
                strlen($w->value) > 10 => new Long(),
                $w->value === '' => 0,
                default => $w->value,
            })
            ->pipeError(static fn (Long $e): bool => true)
            // a handler naming no class takes every error: PHPStan cannot tell which those are
            // @phpstan-ignore argument.templateType
            ->pipeError(static fn (mixed $e): float => 1.5)
            ->describe());

        self::assertSame(['string', 'int', 'bool', 'float'], self::at($exported, 'value'));
        self::assertSame(['DomainError'], self::at($exported, 'stages', 2, 'takes'));
    }

    public function testABrokenPipeLeavesUnlessAHandlerTakesIt(): void
    {
        $breaks = Pipeline::for(Word::class)->pipe(
            static fn (Word $w): Word|Long => strlen($w->value) > 10 ? new Long() : $w,
        );
        $handled = self::json($breaks->pipeError(#[NoThrow] static function (BrokenPipe $e): string {
            return 'broken';
        })->describe());
        $other = self::json($breaks->pipeError(#[NoThrow] static function (Long $e): string {
            return 'long';
        })->describe());

        self::assertSame([false, '1'], [self::at($handled, 'broken'), self::at($handled, 'throws')]);
        self::assertSame([true, null], [self::at($other, 'broken'), self::at($other, 'throws')]);
    }

    public function testOnlyAGenericStepOrTeeIsBoundAndOnlyAClosuresTitleIsTheTypesBound(): void
    {
        $keep = new class {
            /**
             * @template T of DomainError
             * @param T $e
             * @return T
             */
            public function __invoke(DomainError $e): DomainError
            {
                return $e;
            }
        };
        $boxed = new class {
            /**
             * @template T
             * @param T $in
             * @return Box<T>
             */
            public function __invoke(mixed $in): Box
            {
                return new Box($in);
            }
        };
        $wrap = /**
         * @template T
         * @param T $in
         * @return list<T>
         */ static fn (mixed $in): array => [$in];
        $stages = self::list(self::json(Pipeline::for(Word::class)
            ->pipe(new CheckLength())
            ->pipe($boxed)
            ->pipe($wrap)
            ->pipe($wrap, 'Wrapped')
            ->pipeError($keep)
            ->describe()), 'stages');

        $title = self::at($stages, 1, 'title');
        self::assertIsString($title);
        self::assertStringStartsWith('class@anonymous', $title, 'a class keeps its title');
        self::assertSame(
            ['Box<Word>', 'Box<Word> → list<Box<Word>>', 'Wrapped'],
            [self::at($stages, 2, 'inputType'), self::at($stages, 2, 'title'), self::at($stages, 3, 'title')],
        );
        self::assertSame(
            'T',
            self::at($stages, 4, 'inputType'),
            'a handler takes errors: its template is not bound by the value',
        );
    }

    public function testFilesAreRelativeToARootGivenWithASlashOrThroughALinkAndLeftOutOutsideIt(): void
    {
        $root = dirname(__DIR__);
        $check = Pipeline::for(Word::class)->pipe(new CheckLength())->describe();
        self::assertSame('tests/CheckLength.php', self::at(PipelineExport::of($check, "$root/"), 'stages', 0, 'file'));

        $step = static fn (string $file): PipelineDescription => new PipelineDescription(
            'P',
            'Word',
            [new StepDescription('step', 'Step', 'Word', 'Word', file: $file, line: 1)],
        );
        self::assertArrayNotHasKey(
            'file',
            (array) self::at(PipelineExport::of($step('/nowhere/Gone.php'), $root), 'stages', 0),
            'a file outside the root (and gone)',
        );
        self::assertSame(
            'Gone.php',
            self::at(PipelineExport::of($step('/nowhere/Gone.php'), '/nowhere/'), 'stages', 0, 'file'),
            'a root that is not there, given with a slash',
        );

        $folder = sys_get_temp_dir() . '/turnout-link-' . bin2hex(random_bytes(4));
        mkdir("$folder/real/src", 0o777, true);
        symlink("$root/tests/CheckLength.php", "$folder/real/src/Step.php");
        symlink("$folder/real", "$folder/project");
        try {
            self::assertSame(
                'src/Step.php',
                self::at(PipelineExport::of($step("$folder/real/src/Step.php"), "$folder/real"), 'stages', 0, 'file'),
                'a link in the root to a file elsewhere: where the project has it',
            );
            self::assertSame(
                'src/Step.php',
                self::at(
                    PipelineExport::of($step("$folder/project/src/Step.php"), "$folder/project"),
                    'stages',
                    0,
                    'file',
                ),
                'the root a link too',
            );
        } finally {
            exec('rm -rf ' . escapeshellarg($folder));
        }
    }

    public function testPackagesComposerListsWithoutANameOrAFolderAreSkipped(): void
    {
        $project = sys_get_temp_dir() . '/turnout-installed-' . bin2hex(random_bytes(4));
        mkdir("$project/vendor/tkotosz", 0o777, true);
        mkdir("$project/vendor/composer");
        symlink(dirname(__DIR__), "$project/vendor/tkotosz/turnout-pipeline");
        file_put_contents("$project/vendor/composer/installed.json", (string) json_encode(['packages' => [
            'not a package',
            ['install-path' => '../tkotosz/turnout-pipeline'],
            ['name' => 'acme/no-folder'],
            ['name' => 'tkotosz/turnout-pipeline', 'install-path' => '../tkotosz/turnout-pipeline'],
        ]]));
        try {
            $document = PipelineExport::of(Pipeline::for(Word::class)->pipe(new CheckLength())->describe(), $project);
            self::assertSame(
                'vendor/tkotosz/turnout-pipeline/tests/CheckLength.php',
                self::at($document, 'stages', 0, 'file'),
            );
        } finally {
            exec('rm -rf ' . escapeshellarg($project));
        }
    }

    public function testAPipelineMadeByAClassWritesOnlyWhatIsKnownOfIt(): void
    {
        $document = PipelineExport::of(new PipelineDescription('Made', 'Word', [], Word::class));

        self::assertSame(Word::class, $document['madeBy'] ?? null);
        self::assertArrayNotHasKey('file', $document);
        self::assertArrayNotHasKey('line', $document);
    }

    public function testAGenericDomainErrorIsAnErrorListedOnce(): void
    {
        $stage = self::at(self::json(Pipeline::for(Word::class)->pipe(new CheckWordStep())->describe()), 'stages', 0);

        self::assertSame([['Word'], ['Invalid', 'Long']], [self::at($stage, 'value'), self::at($stage, 'errors')]);
    }

    public function testTheVersionIsTheSameForTheSamePipeline(): void
    {
        // names with characters JSON may escape: the version is of the document as written
        $document = PipelineExport::of(
            Pipeline::for(Word::class, 'Grüße/Größe')->pipe(new CheckLength(), 'Prüfe/Länge')->describe(),
        );

        self::assertSame('8979b8dd67c6', $document['version']);
    }

    private static function json(PipelineDescription $pipeline): mixed
    {
        $document = PipelineExport::of($pipeline);
        Documents::assertValid($document);

        return json_decode(json_encode($document, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    }

    /** What is found in exported data at a path of keys. */
    private static function at(mixed $data, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                self::fail('nothing at ' . implode('.', $path));
            }
            $data = $data[$key];
        }

        return $data;
    }

    /** @return list<mixed> */
    private static function list(mixed $data, string|int ...$path): array
    {
        $found = self::at($data, ...$path);
        self::assertIsList($found);

        return $found;
    }
}

/** A word checked, giving the errors of validation (generic, two kinds) or one of its own. */
final class CheckWordStep
{
    /** @return Word|Invalid<Long>|Invalid<Empty_>|Long */
    public function __invoke(Word $word): Word|Invalid|Long
    {
        return match (true) {
            $word->value === '' => new Invalid(['length' => new Empty_()]),
            strlen($word->value) > 20 => new Long(),
            strlen($word->value) > 10 => new Invalid(['length' => new Long()]),
            default => $word,
        };
    }
}
