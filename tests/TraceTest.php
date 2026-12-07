<?php

declare(strict_types=1);

namespace Turnout\Tests;

use PHPUnit\Framework\TestCase;
use Turnout\BrokenPipe;
use Turnout\Examples\Users\App;
use Turnout\Examples\Users\Request;
use Turnout\Examples\Users\User;
use Turnout\Examples\Users\Users;
use Turnout\NoThrow;
use Turnout\Picture\Export;
use Turnout\Pipeline;
use Turnout\Trace\Keep;
use Turnout\Trace\Recorder;
use Turnout\Trace\Summary;
use Turnout\Trace\Traces;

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
        $app = self::app();
        $recorder = new Recorder($app);

        $app->run(new Request('POST', '/users', ['name' => 'ada2', 'email' => 'ada@example.com', 'password' => 'correct horse', 'confirm' => 'correct horse', 'terms' => 'yes']), $recorder);

        $titles = self::titles(Export::of($app->describe()));
        $ran = array_map(static fn (array $e): string => $titles[$e['stage']] . ' ' . $e['event'] . ' ' . $e['value']['type'], $recorder->events());
        self::assertSame([
            'choose in Request',
            'Route in Request',
            'Route out Request',
            'validate all in Request',
            'CheckName in Request', 'CheckName out string',
            'CheckEmail in Request', 'CheckEmail out string',
            'CheckPassword in Request', 'CheckPassword out string',
            'CheckConfirmation in Request', 'CheckConfirmation out string',
            'CheckTerms in Request', 'CheckTerms out bool',
            'validate all out array(5)',
            'Make the user in array(5)', 'Make the user out User',
            'SaveUser in User',
            'SaveUser out UserAlreadyExists',
            'Answer a conflict in UserAlreadyExists',
            'LogConflict in UserAlreadyExists', 'LogConflict out null',
            'Conflict in UserAlreadyExists', 'Conflict out Response',
            'Answer a conflict out Response',
            'choose out Response',
        ], $ran);
    }

    public function testAPipelineUsedInTwoPlacesGetsItsEventsAtEach(): void
    {
        $app = self::app();
        $taken = ['name' => 'ada2', 'email' => 'ada@example.com'];
        $first = new Recorder($app);
        $app->run(new Request('POST', '/users', [...$taken, 'password' => 'correct horse', 'confirm' => 'correct horse', 'terms' => 'yes']), $first);
        $second = new Recorder($app);
        $app->run(new Request('POST', '/users/import', rows: [$taken]), $second);

        $titles = self::titles(Export::of($app->describe()));
        $answer = static fn (Recorder $r): array => array_values(array_unique(array_map(static fn (array $e): string => $e['stage'], array_filter($r->events(), static fn (array $e): bool => $titles[$e['stage']] === 'Answer a conflict'))));
        self::assertCount(2, array_unique([...$answer($first), ...$answer($second)]), 'the conflict handler of the sign-up and of the import are two stages');
    }

    public function testAnEachGivesTheEventsOfEveryItem(): void
    {
        $app = self::app();
        $recorder = new Recorder($app);
        $app->run(new Request('GET', '/users'), $recorder);

        $titles = self::titles(Export::of($app->describe()));
        $described = array_filter($recorder->events(), static fn (array $e): bool => $titles[$e['stage']] === 'Describe' && $e['event'] === 'out');
        self::assertCount(2, $described, 'once per user');
    }

    public function testFailuresOnlyKeepsTheRunsWhereSomethingBroke(): void
    {
        $traces = new Traces($this->folder, Keep::Failures);
        $app = self::app();
        $fragile = Pipeline::for(Text::class, 'Fragile')
            ->pipe(static fn (Text $t): string => $t->value === '' ? throw new \RuntimeException('empty') : $t->value)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');

        $traces->run('Users', $app, new Request('GET', '/users/ada'));
        $traces->run('Users', $app, new Request('GET', '/users/bob'));      // a 404 answered: the flow working
        $traces->run('Fragile', $fragile, new Text('fine'));
        $traces->run('Fragile', $fragile, new Text(''), 'an empty text');

        self::assertSame([], $traces->runs('Users'));
        $runs = $traces->runs('Fragile');
        self::assertCount(1, $runs);
        self::assertSame(['value', true, 'string', 'an empty text'], [$runs[0]['outcome'], $runs[0]['failed'], $runs[0]['result']['type'], $runs[0]['label']]);
        $trace = $traces->trace('Fragile', $runs[0]['id']);
        self::assertNotNull($trace);
        self::assertSame(['Fragile', 'failed'], [$trace['pipeline'], $trace['events'][1]['event'] ?? null]);
    }

    public function testEveryRunIsKeptUpToTheMostOldestRemovedFirst(): void
    {
        $traces = new Traces($this->folder, Keep::Every, most: 2);
        $app = self::app();
        foreach (['/users/ada', '/users/alan', '/users/bob'] as $path) {
            $traces->run('Users', $app, new Request('GET', $path));
        }

        $runs = $traces->runs('Users');
        self::assertCount(2, $runs);
        self::assertGreaterThan($runs[1]['id'], $runs[0]['id'], 'newest first');
    }

    public function testValuesAreLeftOutUnlessAskedFor(): void
    {
        $app = self::app();
        $request = new Request('GET', '/users');
        $without = new Traces($this->folder . '/without', Keep::Every);
        $with = new Traces($this->folder . '/with', Keep::Every, values: true);
        $without->run('Users', $app, $request);
        $with->run('Users', $app, $request);

        $text = static fn (Traces $t): array => array_values(array_filter(array_map(static fn (array $e): ?string => $e['value']['text'] ?? null, $t->trace('Users', $t->runs('Users')[0]['id'])['events'] ?? [])));
        self::assertSame([], $text($without));
        self::assertContains('"ada <ada@example.com>"', $text($with));
        array_map(unlink(...), [...glob("$this->folder/without/*/*.json") ?: [], ...glob("$this->folder/with/*/*.json") ?: []]);
        array_map(rmdir(...), [...glob("$this->folder/without/*") ?: [], ...glob("$this->folder/with/*") ?: [], "$this->folder/without", "$this->folder/with"]);
    }

    public function testAnExceptionLeavingTheRunIsRecordedThenThrownOn(): void
    {
        $exception = new \LogicException('the claim was wrong');
        $pipeline = Pipeline::for(Text::class, 'Wrong claim')
            // @phpstan-ignore noThrow.arrowFunction (a wrong claim, on purpose)
            ->pipe(#[NoThrow] static fn (Text $t): string => throw $exception)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');
        $traces = new Traces($this->folder, Keep::Failures);

        try {
            $traces->run('Wrong claim', $pipeline, new Text('x'));
            self::fail('thrown on');
        } catch (\LogicException $thrown) {
            self::assertSame($exception, $thrown);
        }
        self::assertSame(['thrown', 'LogicException'], [$traces->runs('Wrong claim')[0]['outcome'] ?? null, $traces->runs('Wrong claim')[0]['result']['type'] ?? null]);
    }

    public function testAValueKeptIsShownShort(): void
    {
        $response = new \Turnout\Examples\Users\Response(409, 'ada@example.com is taken');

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
        self::assertNull(new Traces($this->folder)->trace('Users', '../../etc/passwd'));
    }

    /** @return Pipeline<Request, \Turnout\Examples\Users\Response, never> */
    private static function app(): Pipeline
    {
        return App::pipeline(new Users(['ada' => new User('ada', 'ada@example.com'), 'alan' => new User('alan', 'alan@example.org')]));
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
