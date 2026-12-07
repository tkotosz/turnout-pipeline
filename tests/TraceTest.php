<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use PHPUnit\Framework\TestCase;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\NoThrow;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Trace\Keep;
use Turnout\Pipeline\Trace\Recorder;
use Turnout\Pipeline\Trace\Summary;
use Turnout\Pipeline\Trace\Traces;
use Turnout\Pipeline\Viewer\Export;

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
    public function __construct(public string $method, public string $path, public array $body = [], public array $rows = [])
    {
    }
}

/** Runs recorded: every event tied to its stage on the board, and kept as files. */
final class TraceTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/turnout-traces-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob("$this->folder/*/*.json") ?: [] as $file) {
            unlink($file);
        }
        foreach (glob("$this->folder/*") ?: [] as $folder) {
            rmdir($folder);
        }
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
    }

    public function testEveryEventIsTiedToItsStageOnTheBoard(): void
    {
        $words = self::words();
        $recorder = new Recorder($words);

        $words->run(new Word('extraordinarily'), $recorder);

        $titles = self::titles(Export::of($words->describe()));
        $ran = array_map(static fn (array $e): string => $titles[$e['stage']] . ' ' . $e['event'] . ' ' . $e['value']['type'], $recorder->events());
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
        $first = new Recorder($words);
        $words->run(new Word('extraordinarily'), $first);
        $second = new Recorder($words);
        $words->run(new Word('one,extraordinarily'), $second);

        $titles = self::titles(Export::of($words->describe()));
        $answer = static fn (Recorder $r): array => array_values(array_unique(array_map(static fn (array $e): string => $e['stage'], array_filter($r->events(), static fn (array $e): bool => $titles[$e['stage']] === 'Answer too long'))));
        self::assertCount(2, array_unique([...$answer($first), ...$answer($second)]), 'the handler of one word and of many words are two stages');
    }

    public function testAnEachGivesTheEventsOfEveryItem(): void
    {
        $words = self::words();
        $recorder = new Recorder($words);
        $words->run(new Word('one,two'), $recorder);

        $titles = self::titles(Export::of($words->describe()));
        $checked = array_filter($recorder->events(), static fn (array $e): bool => $titles[$e['stage']] === 'CheckLength' && $e['event'] === 'out');
        self::assertCount(2, $checked, 'once per word');
    }

    public function testFailuresOnlyKeepsTheRunsWhereSomethingBroke(): void
    {
        $traces = new Traces($this->folder, Keep::Failures);
        $words = self::words();
        $fragile = Pipeline::for(Word::class, 'Fragile')
            ->pipe(static fn (Word $w): string => $w->value === '' ? throw new \RuntimeException('empty') : $w->value)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');

        $traces->run('Words', $words, new Word('one'));
        $traces->run('Words', $words, new Word('extraordinarily'));   // a word too long, answered: the flow working
        $traces->run('Fragile', $fragile, new Word('fine'));
        $traces->run('Fragile', $fragile, new Word(''), 'an empty word');

        self::assertSame([], $traces->runs('Words'));
        $runs = $traces->runs('Fragile');
        self::assertCount(1, $runs);
        self::assertSame(['value', true, 'string', 'an empty word'], [$runs[0]['outcome'], $runs[0]['failed'], $runs[0]['result']['type'], $runs[0]['label']]);
        $trace = $traces->trace('Fragile', $runs[0]['id']);
        self::assertNotNull($trace);
        self::assertSame(['Fragile', 'failed'], [$trace['pipeline'], $trace['events'][1]['event'] ?? null]);
    }

    public function testEveryRunIsKeptUpToTheMostOldestRemovedFirst(): void
    {
        $traces = new Traces($this->folder, Keep::Every, most: 2);
        $words = self::words();
        foreach (['one', 'two', 'three'] as $word) {
            $traces->run('Words', $words, new Word($word));
        }

        $runs = $traces->runs('Words');
        self::assertCount(2, $runs);
        self::assertGreaterThan($runs[1]['id'], $runs[0]['id'], 'newest first');
    }

    public function testValuesAreLeftOutUnlessAskedFor(): void
    {
        $words = self::words();
        $word = new Word('ada');
        $without = new Traces($this->folder . '/without', Keep::Every);
        $with = new Traces($this->folder . '/with', Keep::Every, values: true);
        $without->run('Words', $words, $word);
        $with->run('Words', $words, $word);

        $text = static fn (Traces $t): array => array_values(array_filter(array_map(static fn (array $e): ?string => $e['value']['text'] ?? null, $t->trace('Words', $t->runs('Words')[0]['id'])['events'] ?? [])));
        self::assertSame([], $text($without));
        self::assertContains('"one word: ada"', $text($with));
        array_map(unlink(...), [...glob("$this->folder/without/*/*.json") ?: [], ...glob("$this->folder/with/*/*.json") ?: []]);
        array_map(rmdir(...), [...glob("$this->folder/without/*") ?: [], ...glob("$this->folder/with/*") ?: [], "$this->folder/without", "$this->folder/with"]);
    }

    public function testAnExceptionLeavingTheRunIsRecordedThenThrownOn(): void
    {
        $exception = new \LogicException('the claim was wrong');
        $pipeline = Pipeline::for(Word::class, 'Wrong claim')
            // @phpstan-ignore noThrow.arrowFunction (a wrong claim, on purpose)
            ->pipe(#[NoThrow] static fn (Word $w): string => throw $exception)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');
        $traces = new Traces($this->folder, Keep::Failures);

        try {
            $traces->run('Wrong claim', $pipeline, new Word('x'));
            self::fail('thrown on');
        } catch (\LogicException $thrown) {
            self::assertSame($exception, $thrown);
        }
        self::assertSame(['thrown', 'LogicException'], [$traces->runs('Wrong claim')[0]['outcome'] ?? null, $traces->runs('Wrong claim')[0]['result']['type'] ?? null]);
    }

    public function testAValueKeptIsShownShort(): void
    {
        $response = new Response(409, 'ada@example.com is taken');

        self::assertSame(['type' => 'Response', 'text' => 'Response(status: 409, body: "ada@example.com is taken")', 'full' => ['@' => 'Response', 'status' => 409, 'body' => 'ada@example.com is taken']], Summary::of($response, true));
        // the whole value: every field, nested
        $request = new Request('POST', '/users', ['name' => 'ada', 'email' => 'ada@example.com'], [['name' => 'x']]);
        self::assertSame(['@' => 'Request', 'method' => 'POST', 'path' => '/users', 'body' => ['name' => 'ada', 'email' => 'ada@example.com'], 'rows' => [['name' => 'x']]], Summary::of($request, true)['full'] ?? null);
        self::assertSame(['type' => 'Response'], Summary::of($response, false), 'values left out: the type only');
        self::assertSame('Request(method: "GET", path: "/users", body: list(0), …)', Summary::of(new Request('GET', '/users'), true)['text'] ?? null, 'the first three fields, then …');
        $broken = Summary::of(new BrokenPipe(new \RuntimeException('disk full'), 'Log', 'Write the log'), true);
        self::assertSame(['BrokenPipe: RuntimeException', true, true, 'disk full'], [$broken['type'], $broken['error'] ?? null, $broken['broken'] ?? null, $broken['text'] ?? null]);
        self::assertSame(['@' => 'BrokenPipe', 'exception' => ['@' => 'RuntimeException', 'message' => 'disk full'], 'step' => 'Log', 'name' => 'Write the log'], $broken['full'] ?? null);
    }

    public function testAnIdOutsideTheFolderIsRefused(): void
    {
        self::assertNull(new Traces($this->folder)->trace('Words', '../../etc/passwd'));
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
            ->pipe(static fn (Word $w): Word|NotAccepted => str_contains($w->value, ',') ? new NotAccepted() : $w, 'Only one')
            ->pipe(Pipeline::validateAll([
                'value' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value, 'Read it'),
                'length' => Pipeline::for(Word::class)->pipe(static fn (Word $w): int => strlen($w->value), 'Count it'),
            ]))
            ->pipe(static fn (array $word): Word => new Word($word['value']), 'Make the word')
            ->pipe(new CheckLength())
            ->pipe(static fn (Word $w): string => "one word: $w->value", 'Answer')
            ->pipeError($answerLong);
        $many = Pipeline::for(Word::class, 'Many words')
            ->pipe(static fn (Word $w): Word|NotAccepted => str_contains($w->value, ',') ? $w : new NotAccepted(), 'Only many')
            ->pipe(
                /** @return list<Word> */
                static fn (Word $w): array => array_map(static fn (string $part): Word => new Word($part), explode(',', $w->value)),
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
            $held = [...(is_array($stage['pipeline'] ?? null) ? [$stage['pipeline']] : []), ...(is_array($stage['choices'] ?? null) ? $stage['choices'] : []), ...(is_array($stage['parts'] ?? null) ? $stage['parts'] : [])];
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
