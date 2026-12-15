<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tkotosz\NoThrow\NoThrow;
use Tkotosz\Types\Type;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Trace\Describer;
use Turnout\Pipeline\Trace\Recorder;
use Turnout\Pipeline\Trace\Summary;

/** A value with two fields, as a trace shows it. */
final readonly class Response
{
    public function __construct(public int $status, public string $body)
    {
    }
}

/** A value with more fields than a trace shows in short, some of them lists. */
final readonly class Request
{
    /**
     * @param array<string, string> $body
     * @param list<array<string, string>> $rows
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $body = [],
        public array $rows = [],
    ) {
    }
}

/** A value keeping its data private: a trace shows it as a describer does. */
final class Sealed
{
    public function __construct(private string $kept, private string $apiKey)
    {
    }

    /** @return array{kept: string, apiKey: string} */
    public function open(): array
    {
        return ['kept' => $this->kept, 'apiKey' => $this->apiKey];
    }
}

/** Describes a Sealed value; fails on one keeping nothing. */
final class OpensSealed implements Describer
{
    public function describe(object $value): ?array
    {
        if (!$value instanceof Sealed) {
            return null;
        }

        return $value->open()['kept'] === '' ? throw new RuntimeException('nothing kept') : $value->open();
    }
}

/** A step named like a secret: what it takes and gives is kept as *** as a whole. */
final class HashPassword
{
    #[NoThrow]
    public function __invoke(string $password): string
    {
        return strrev($password);
    }
}

/** Runs recorded: every event tied to its stage in the export, the whole run as data. */
final class TraceTest extends TestCase
{
    public function testEveryEventIsTiedToItsStageOnTheBoard(): void
    {
        $words = self::words();
        $recorder = new Recorder($words);

        $word = new Word('extraordinarily');
        $trace = $recorder->trace($word, $words->run($word, $recorder));

        $titles = self::titles(PipelineExport::of($words->describe()));
        $ran = array_map(
            static fn (array $e): string => $titles[$e['stage']] . ' ' . $e['event'] . ' ' . $e['value']['type'],
            $trace['events'],
        );
        self::assertSame([
            'choose in Word',
            'Only one in Word', 'Only one out Word',
            'validate all in Word',
            'Read it in Word', 'Read it out string',
            'Count it in Word', 'Count it out int',
            'validate all out array(2)',
            'Make the word in array(2)', 'Make the word out Word',
            'CheckLength in Word', 'CheckLength out Long',
            'Answer too long in Long',
            'Log it in Long', 'Log it out null',
            'Say so in Long', 'Say so out string',
            'Answer too long out string',
            'choose out string',
        ], $ran);
    }

    public function testAPipelineUsedInTwoPlacesGetsItsEventsAtEach(): void
    {
        $words = self::words();
        $titles = self::titles(PipelineExport::of($words->describe()));
        $answer = static function (Word $word) use ($words, $titles): array {
            $recorder = new Recorder($words);
            $events = $recorder->trace($word, $words->run($word, $recorder))['events'];

            return array_values(array_unique(array_map(
                static fn (array $e): string => $e['stage'],
                array_filter($events, static fn (array $e): bool => $titles[$e['stage']] === 'Answer too long'),
            )));
        };
        self::assertCount(
            2,
            array_unique([...$answer(new Word('extraordinarily')), ...$answer(new Word('one,extraordinarily'))]),
            'the handler of one word and of many words are two stages',
        );
    }

    public function testATeeHoldingAConstructIsTracedAsTheTee(): void
    {
        $tee = Pipeline::for(Type::listOf(Word::class))->tee(
            Pipeline::each(Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value)),
        );
        $recorder = new Recorder($tee);
        $words = [new Word('one')];
        $events = $recorder->trace($words, $tee->run($words, $recorder))['events'];

        // the tee (0), the each it holds (0.0.0), the item's step (0.0.0.0.0): the stages of the export
        $stages = [
            ['0', 'in'],
            ['0.0.0', 'in'],
            ['0.0.0.0.0', 'in'],
            ['0.0.0.0.0', 'out'],
            ['0.0.0', 'out'],
            ['0', 'out'],
        ];
        self::assertSame($stages, array_map(static fn (array $e): array => [$e['stage'], $e['event']], $events));
    }

    public function testAnEachGivesTheEventsOfEveryItem(): void
    {
        $words = self::words();
        $recorder = new Recorder($words);
        $word = new Word('one,two');
        $events = $recorder->trace($word, $words->run($word, $recorder))['events'];

        $titles = self::titles(PipelineExport::of($words->describe()));
        $checked = array_filter(
            $events,
            static fn (array $e): bool => $titles[$e['stage']] === 'CheckLength' && $e['event'] === 'out',
        );
        self::assertCount(2, $checked, 'once per word');
    }

    public function testATraceNamesItsPipelineAndTheVersionItRanOn(): void
    {
        $words = self::words();
        $recorder = new Recorder($words);
        $word = new Word('one');
        $trace = $recorder->trace($word, $words->run($word, $recorder), 'one word');

        self::assertSame(
            ['turnout.trace/1', 'Words', PipelineExport::of($words->describe())['version'], 'one word'],
            [$trace['format'], $trace['pipeline'], $trace['version'], $trace['label']],
        );
        self::assertSame(['value', false, 'string'], [$trace['outcome'], $trace['failed'], $trace['result']['type']]);
        self::assertMatchesRegularExpression('/^\d{8}-\d{6}-\d{6}-[0-9a-f]{4}$/', $trace['id']);
    }

    public function testTheRunsIdIsKnownBeforeTheRunAndTheDocumentCarriesIt(): void
    {
        $words = self::words();
        $before = new DateTimeImmutable()->format('Ymd-His');
        $recorder = new Recorder($words);
        $id = $recorder->id();

        self::assertMatchesRegularExpression('/^\d{8}-\d{6}-\d{6}-[0-9a-f]{4}$/', $id);
        self::assertGreaterThanOrEqual($before, substr($id, 0, 15), 'the time the recorder was made');
        $word = new Word('one');
        self::assertSame($id, $recorder->trace($word, $words->run($word, $recorder))['id']);
        self::assertSame($id, $recorder->thrown($word, new LogicException('thrown'))['id']);
        self::assertSame($id, $recorder->id(), 'the same id, however often asked');
        self::assertNotSame($id, new Recorder($words)->id(), 'a run of its own, an id of its own');
    }

    public function testATraceSaysWhetherSomethingBroke(): void
    {
        $words = self::words();
        $fragile = Pipeline::for(Word::class, 'Fragile')
            ->pipe(static fn (Word $w): string => $w->value === '' ? throw new RuntimeException('empty') : $w->value)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');
        $traced = static function (Pipeline $pipeline, Word $word): array {
            $recorder = new Recorder($pipeline);

            return $recorder->trace($word, $pipeline->run($word, $recorder));
        };

        // a word too long, answered: a domain error handled is the flow working
        self::assertSame(
            ['value', false],
            [
                $traced($words, new Word('extraordinarily'))['outcome'],
                $traced($words, new Word('extraordinarily'))['failed'],
            ],
        );
        // a step that threw, its BrokenPipe answered: the run ended with a value, and something broke
        $broken = $traced($fragile, new Word(''));
        self::assertSame(
            ['value', true, 'failed'],
            [$broken['outcome'], $broken['failed'], $broken['events'][1]['event'] ?? null],
        );
    }

    public function testEveryKindOfRunIsADocumentItsSchemaAccepts(): void
    {
        $words = self::words();
        $fragile = Pipeline::for(Word::class, 'Fragile')
            ->pipe(static fn (Word $w): string => $w->value === '' ? throw new RuntimeException('empty') : $w->value)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');
        $unanswered = Pipeline::for(Word::class, 'Unanswered')->pipe(new CheckLength());
        $runs = [];
        $cases = [
            [$words, 'extraordinarily', false],
            [$words, 'ada', true],
            [$fragile, '', true],
            [$unanswered, 'extraordinarily', true],
        ];
        foreach ($cases as [$pipeline, $value, $values]) {
            $recorder = new Recorder($pipeline, values: $values);
            $word = new Word($value);
            $runs[] = $recorder->trace($word, $pipeline->run($word, $recorder), "$value");
        }
        $recorder = new Recorder($fragile);
        $runs[] = $recorder->thrown(new Word('x'), new LogicException('thrown'));

        self::assertSame(['value', 'value', 'value', 'error', 'thrown'], array_column($runs, 'outcome'));
        foreach ($runs as $run) {
            Documents::assertValid($run);
        }
    }

    public function testARecorderKeepsNoValuesUnlessAskedTo(): void
    {
        $pipeline = Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value);
        $recorder = new Recorder($pipeline);
        $word = new Word('ada');
        $trace = $recorder->trace($word, $pipeline->run($word, $recorder));

        self::assertSame(['type' => 'Word'], $trace['input']);
    }

    public function testWhatAStepGivenANameLikeASecretGivesIsKeptAsStars(): void
    {
        $pipeline = Pipeline::for(Word::class)->pipe(
            static fn (Word $w): string => strrev($w->value),
            'Hash the password',
        );
        $recorder = new Recorder($pipeline, values: true);
        $word = new Word('ada');
        $events = $recorder->trace($word, $pipeline->run($word, $recorder))['events'];

        self::assertSame('***', $events[1]['value']['text'] ?? null);
    }

    public function testARunIsFailedWhenAStepGaveABrokenPipeThoughItWasHandled(): void
    {
        $pipeline = Pipeline::for(Word::class)
            ->pipe(
                static fn (Word $w): Word|BrokenPipe => $w->value === 'ada'
                    ? new BrokenPipe(new RuntimeException('down'), 'step')
                    : $w,
            )
            ->pipeError(#[NoThrow] static function (BrokenPipe $e): string {
                return 'handled';
            });
        $recorder = new Recorder($pipeline);
        $word = new Word('ada');
        $trace = $recorder->trace($word, $pipeline->run($word, $recorder));

        self::assertSame(['value', true], [$trace['outcome'], $trace['failed']]);
    }

    public function testValuesAreLeftOutUnlessAskedFor(): void
    {
        $words = self::words();
        $word = new Word('ada');
        $text = static function (bool $values) use ($words, $word): array {
            $recorder = new Recorder($words, values: $values);
            $trace = $recorder->trace($word, $words->run($word, $recorder));

            return array_values(array_filter(array_map(
                static fn (array $e): ?string => $e['value']['text'] ?? null,
                $trace['events'],
            )));
        };

        self::assertSame([], $text(false));
        self::assertContains('"one word: ada"', $text(true));
    }

    public function testADescriberTellsWhatAnObjectKeepsPrivate(): void
    {
        $summary = new Summary(true, [new OpensSealed()], Recorder::SECRETS);

        self::assertSame(
            ['@' => 'Sealed', 'kept' => 'a note', 'apiKey' => '***'],
            $summary->of(new Sealed('a note', 'k-123'))['full'] ?? null,
        );
        self::assertSame(
            'Response(status: 200, body: "a note")',
            $summary->of(new Response(200, 'a note'))['text'] ?? null,
            'one it does not know: its public fields',
        );
        self::assertSame(
            ['@' => 'Sealed'],
            $summary->of(new Sealed('', 'k-123'))['full'] ?? null,
            'a describer failing: its public fields (none)',
        );
        self::assertSame(
            [
                '@' => 'Request',
                'method' => 'POST',
                'path' => '/',
                'body' => ['sealed' => ['@' => 'Sealed', 'kept' => 'x', 'apiKey' => '***']],
                'rows' => [],
            ],
            (new Summary(true, [new OpensSealed()], ['apikey']))->of([
                '@' => 'Request',
                'method' => 'POST',
                'path' => '/',
                'body' => ['sealed' => new Sealed('x', 'y')],
                'rows' => [],
            ])['full'] ?? null,
            'nested, described too',
        );
    }

    public function testWhatIsNamedLikeASecretIsKeptAsStars(): void
    {
        $summary = new Summary(true, [], Recorder::SECRETS);
        $body = [
            'name' => 'ada',
            'password' => 'p4ss',
            'confirm_password' => 'p4ss',
            'X-Api-Key' => 'k',
            'Authorization' => ['Bearer t'],
            'csrfToken' => 'c',
            'Set-Cookie' => ['s=1'],
        ];

        self::assertSame(
            [
                'name' => 'ada',
                'password' => '***',
                'confirm_password' => '***',
                'X-Api-Key' => '***',
                'Authorization' => '***',
                'csrfToken' => '***',
                'Set-Cookie' => '***',
            ],
            $summary->of($body)['full'] ?? null,
        );
        self::assertSame(
            'stdClass(user: "ada", token: ***)',
            $summary->of((object) ['user' => 'ada', 'token' => 't'])['text'] ?? null,
            'in the short text too',
        );
        self::assertSame(
            ['name' => 'ada', 'pin' => '***'],
            (new Summary(true, [], ['pin']))->of(['name' => 'ada', 'pin' => '1234'])['full'] ?? null,
            'the words given instead',
        );
        self::assertSame(
            ['type' => 'array(1)'],
            (new Summary(false, [], Recorder::SECRETS))->of(['password' => 'p']),
            'values left out: nothing to mask',
        );
    }

    public function testWhatAStepNamedLikeASecretTakesAndGivesIsKeptAsStars(): void
    {
        $pipeline = Pipeline::for(Word::class, 'Sign up')
            ->pipe(Pipeline::all([
                'name' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value),
                'password' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value),
            ]))
            ->pipe(static fn (array $parts): string => $parts['password'])
            ->pipe(new HashPassword());
        $recorder = new Recorder($pipeline, values: true);
        $trace = $recorder->trace(new Word('p4ss'), $pipeline->run(new Word('p4ss'), $recorder));
        $shown = [];
        foreach ($trace['events'] as $event) {
            $shown[$event['stage'] . ' ' . $event['event']] = $event['value']['text'] ?? null;
        }

        self::assertSame('"p4ss"', $shown['0.name.0 out'], 'the part named name');
        self::assertSame(
            ['***', '***'],
            [$shown['0.password.0 in'], $shown['0.password.0 out']],
            'the part named password',
        );
        self::assertSame(['***', '***'], [$shown['2 in'], $shown['2 out']], 'a step whose class says password');
        self::assertSame(
            '"p4ss"',
            $shown['1 out'],
            'a closure taking a password out of an array: not named, not masked; the key would be',
        );
        $last = $trace['events'][count($trace['events']) - 1] ?? null;
        self::assertSame(['type' => 'string', 'text' => '***', 'full' => '***'], $last['value'] ?? null);
        Documents::assertValid($trace);
    }

    public function testAnExceptionLeavingTheRunIsTracedAsThrown(): void
    {
        $exception = new LogicException('the claim was wrong');
        $pipeline = Pipeline::for(Word::class, 'Wrong claim')
            // @phpstan-ignore noThrow.arrowFunction (a wrong claim, on purpose)
            ->pipe(#[NoThrow] static fn (Word $w): string => throw $exception)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');
        $recorder = new Recorder($pipeline);
        $word = new Word('x');

        try {
            $pipeline->run($word, $recorder);
            self::fail('thrown on');
        } catch (LogicException $thrown) {
            self::assertSame($exception, $thrown);
            $trace = $recorder->thrown($word, $thrown);
        }
        self::assertSame(
            ['thrown', true, 'LogicException'],
            [$trace['outcome'], $trace['failed'], $trace['result']['type']],
        );
    }

    public function testAValueKeptIsShownShort(): void
    {
        $response = new Response(409, 'ada@example.com is taken');

        self::assertSame(
            [
                'type' => 'Response',
                'text' => 'Response(status: 409, body: "ada@example.com is taken")',
                'full' => ['@' => 'Response', 'status' => 409, 'body' => 'ada@example.com is taken'],
            ],
            (new Summary(true))->of($response),
        );
        // the whole value: every field, nested
        $request = new Request('POST', '/users', ['name' => 'ada', 'email' => 'ada@example.com'], [['name' => 'x']]);
        self::assertSame(
            [
                '@' => 'Request',
                'method' => 'POST',
                'path' => '/users',
                'body' => ['name' => 'ada', 'email' => 'ada@example.com'],
                'rows' => [['name' => 'x']],
            ],
            (new Summary(true))->of($request)['full'] ?? null,
        );
        self::assertSame(['type' => 'Response'], (new Summary(false))->of($response), 'values left out: the type only');
        self::assertSame(
            'Request(method: "GET", path: "/users", body: list(0), …)',
            (new Summary(true))->of(new Request('GET', '/users'))['text'] ?? null,
            'the first three fields, then …',
        );
        $broken = (new Summary(true))->of(new BrokenPipe(new RuntimeException('disk full'), 'Log', 'Write the log'));
        self::assertSame(
            ['BrokenPipe: RuntimeException', true, true, 'disk full'],
            [$broken['type'], $broken['error'] ?? null, $broken['broken'] ?? null, $broken['text'] ?? null],
        );
        self::assertSame(
            [
                '@' => 'BrokenPipe',
                'exception' => ['@' => 'RuntimeException', 'message' => 'disk full'],
                'step' => 'Log',
                'name' => 'Write the log',
                'hint' => null,
            ],
            $broken['full'] ?? null,
        );
    }

    /**
     * A small flow with a stage of every kind: a choose, a guard, a validateAll, steps (a class
     * among them), an each, and a handler pipeline used in two places.
     *
     * @return Pipeline<Word, string, BrokenPipe>
     */
    private static function words(): Pipeline
    {
        $answerLong = Pipeline::for(Long::class, 'Answer too long')
            ->tee(static function (Long $e): void {
            }, 'Log it')
            ->pipe(static fn (Long $e): string => 'too long', 'Say so');
        $one = Pipeline::for(Word::class, 'One word')
            ->pipe(
                static fn (Word $w): Word|NotAccepted => str_contains($w->value, ',') ? new NotAccepted() : $w,
                'Only one',
            )
            ->pipe(Pipeline::validateAll([
                'value' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value, 'Read it'),
                'length' => Pipeline::for(Word::class)->pipe(static fn (Word $w): int => strlen($w->value), 'Count it'),
            ]))
            ->pipe(static fn (array $word): Word => new Word($word['value']), 'Make the word')
            ->pipe(new CheckLength())
            ->pipe(static fn (Word $w): string => "one word: $w->value", 'Answer')
            ->pipeError($answerLong);
        $many = Pipeline::for(Word::class, 'Many words')
            ->pipe(
                static fn (Word $w): Word|NotAccepted => str_contains($w->value, ',') ? $w : new NotAccepted(),
                'Only many',
            )
            ->pipe(
                /** @return list<Word> */
                static fn (Word $w): array => array_map(
                    static fn (string $part): Word => new Word($part),
                    explode(',', $w->value),
                ),
                'Split',
            )
            ->pipe(Pipeline::each(Pipeline::for(Word::class, 'Check every word')->pipe(new CheckLength())))
            ->pipe(static fn (array $words): string => count($words) . ' words', 'Count them')
            ->pipeError($answerLong);

        return Pipeline::for(Word::class, 'Words')
            ->pipe(Pipeline::choose($one, $many))
            ->pipeError(static fn (Empty_|NoneAccepted $e): string => 'nothing to say', 'Nothing to say');
    }

    /**
     * Every stage's title, by its id, nested ones too.
     *
     * @param array<string, mixed> $pipeline
     * @return array<string, string>
     */
    private static function titles(array $pipeline): array
    {
        $titles = [];
        $stages = is_array($pipeline['stages'] ?? null) ? $pipeline['stages'] : [];
        foreach ($stages as $stage) {
            if (!is_array($stage) || !is_string($stage['id'] ?? null) || !is_string($stage['title'] ?? null)) {
                continue;
            }
            $titles[$stage['id']] = $stage['title'];
            $held = [
                ...(is_array($stage['pipeline'] ?? null) ? [$stage['pipeline']] : []),
                ...(is_array($stage['choices'] ?? null) ? $stage['choices'] : []),
                ...(is_array($stage['parts'] ?? null) ? $stage['parts'] : []),
            ];
            foreach ($held as $pipelineHeld) {
                if (is_array($pipelineHeld)) {
                    /** @var array<string, mixed> $pipelineHeld */
                    $titles += self::titles($pipelineHeld);
                }
            }
        }

        return $titles;
    }
}
