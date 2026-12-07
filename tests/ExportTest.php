<?php

declare(strict_types=1);

namespace Turnout\Tests;

use PHPUnit\Framework\TestCase;
use Turnout\BrokenPipe;
use Turnout\Description\PipelineDescription;
use Turnout\Examples\Users\App;
use Turnout\Examples\Users\Users;
use Turnout\Picture\Export;
use Turnout\Pipeline;
use Turnout\Types\Type;

/** A pipeline as the viewer reads it (its JSON): both tracks worked out, each error routed. */
final class ExportTest extends TestCase
{
    public function testEachErrorIsRoutedToTheHandlerThatTakesIt(): void
    {
        $users = self::json(App::pipeline(new Users())->describe());
        $create = self::at($users, 'stages', 0, 'choices', 0);
        $save = self::at($create, 'stages', 3);
        $route = self::at($save, 'routes', 'UserAlreadyExists');
        $handler = array_values(array_filter(self::list($create, 'stages'), static fn (mixed $stage): bool => self::at($stage, 'id') === $route))[0] ?? null;

        self::assertSame(['SaveUser', ['UserAlreadyExists']], [self::at($save, 'title'), self::at($save, 'errors')]);
        self::assertSame(['handler', ['UserAlreadyExists']], [self::at($handler, 'kind'), self::at($handler, 'takes')]);
        // the handler is a pipeline: it gives what its pipeline gives, and holds it
        self::assertSame(['Answer a conflict', ['Response']], [self::at($handler, 'title'), self::at($handler, 'value')]);
        self::assertSame(['UserAlreadyExists', ['LogConflict', 'Conflict', 'AnswerWithoutLog']], [
            self::at($handler, 'pipeline', 'inputType'),
            array_map(static fn (mixed $stage): mixed => self::at($stage, 'title'), self::list($handler, 'pipeline', 'stages')),
        ]);
        self::assertSame(['Response'], self::at($users, 'value'));
        self::assertSame([], self::at($users, 'errors'), 'every error is handled');
        self::assertSame(self::at($users, 'stages', 2, 'id'), self::at($users, 'throws'), 'the last handler takes BrokenPipe');
        // closures given a name show it; one without shows its types
        self::assertSame(['No such page', 'Something broke'], [self::at($users, 'stages', 1, 'title'), self::at($users, 'stages', 2, 'title')]);
        $detail = self::at($users, 'stages', 2, 'detail');
        self::assertIsString($detail);
        self::assertStringStartsWith('closure at', $detail);
    }

    public function testConstructsHoldWhatTheyRun(): void
    {
        $users = self::json(App::pipeline(new Users())->describe());
        $choose = self::at($users, 'stages', 0);

        self::assertSame('choose', self::at($choose, 'kind'));
        self::assertSame(['Create a user', 'Import users', 'List users', 'Get a user', 'Compare two users'], array_map(static fn (mixed $c): mixed => self::at($c, 'name'), self::list($choose, 'choices')));
        self::assertSame(['NoneAccepted'], self::at($choose, 'errors'), 'a choice not taking the request is not an error of choose');
        self::assertSame(['NoneAccepted' => self::at($users, 'stages', 1, 'id')], self::at($choose, 'routes'));

        $validate = self::at($choose, 'choices', 0, 'stages', 1);
        self::assertSame('validateAll', self::at($validate, 'kind'));
        self::assertSame(['name', 'email', 'password', 'confirm', 'terms'], array_map(static fn (mixed $p): mixed => self::at($p, 'name'), self::list($validate, 'parts')));
        self::assertSame(['Invalid'], self::at($validate, 'errors'), "the fields' errors come together");
        self::assertSame(['array{name: string, email: string, password: string, confirm: string, terms: bool}'], self::at($validate, 'value'), 'the values by name');
        self::assertSame(['Make the user', ['User']], [self::at($choose, 'choices', 0, 'stages', 2, 'title'), self::at($choose, 'choices', 0, 'stages', 2, 'value')], 'the next step makes the user');

        $list = self::at($choose, 'choices', 2);
        $nested = self::at($list, 'stages', 1);
        self::assertSame(['pipeline', 'Describe every user', ['list<string>']], [self::at($nested, 'kind'), self::at($nested, 'title'), self::at($nested, 'value')]);
        $each = self::at($nested, 'pipeline', 'stages', 1);
        self::assertSame(['each', 'iterable<User>', 'Describe a user'], [self::at($each, 'kind'), self::at($each, 'inputType'), self::at($each, 'pipeline', 'name')]);
        self::assertSame(['tee', ['list<string>']], [self::at($list, 'stages', 2, 'kind'), self::at($list, 'stages', 2, 'value')], 'a tee passes on its value');

        // an import: every row checked (the problems collected), then each saved
        $import = self::at($choose, 'choices', 1);
        self::assertSame(['validateEach', 'iterable<Row>', ['list<User>'], ['Invalid']], [
            self::at($import, 'stages', 2, 'kind'),
            self::at($import, 'stages', 2, 'inputType'),
            self::at($import, 'stages', 2, 'value'),
            self::at($import, 'stages', 2, 'errors'),
        ]);
        self::assertSame(['each', ['UserAlreadyExists']], [self::at($import, 'stages', 3, 'kind'), self::at($import, 'stages', 3, 'errors')]);
        // a comparison: two named parts, the first error stopping it; the next step compares
        $compare = self::at($choose, 'choices', 4);
        self::assertSame(['all', ['first', 'second'], ['array{first: User, second: User}'], ['UserNotFound'], 'Compare'], [
            self::at($compare, 'stages', 1, 'kind'),
            array_map(static fn (mixed $part): mixed => self::at($part, 'name'), self::list($compare, 'stages', 1, 'parts')),
            self::at($compare, 'stages', 1, 'value'),
            self::at($compare, 'stages', 1, 'errors'),
            self::at($compare, 'stages', 2, 'title'),
        ]);
    }

    public function testExceptionsAreTracedToWhereTheyCanHappen(): void
    {
        $users = self::json(App::pipeline(new Users())->describe());
        $create = self::at($users, 'stages', 0, 'choices', 0);
        $breaks = static fn (mixed $stage): array => [self::at($stage, 'title'), self::at($stage, 'breaks')];

        // a callable marked NoThrow gives no BrokenPipe, one that is not does
        self::assertSame([
            ['Route', false],
            ['validate all', false],
            ['Make the user', false],
            ['SaveUser', true],
            ['Created', false],
            ['Answer a conflict', false],
            ['ReportInvalid', false],
        ], array_map($breaks, self::list($create, 'stages')));
        // the handler pipeline: its log's failure is a domain error, answered inside it
        self::assertSame(['LogUnavailable'], self::at($create, 'stages', 5, 'pipeline', 'stages', 0, 'errors'));
        self::assertSame([], self::at($create, 'stages', 5, 'errors'));
        // the app: every BrokenPipe taken, by a handler that throws nothing
        self::assertFalse(self::at($users, 'broken'));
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
        self::assertSame(['BrokenPipe → string', true], [self::at($exported, 'stages', 1, 'title'), self::at($exported, 'stages', 1, 'breaks')]);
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
        self::assertSame(['handler', [], ['Long']], [self::at($exported, 'stages', 1, 'kind'), self::at($exported, 'stages', 1, 'value'), self::at($exported, 'stages', 1, 'errors')]);
        self::assertSame(['Long' => 'out'], self::at($exported, 'stages', 1, 'routes'));
        self::assertSame([['string'], ['Long']], [self::at($exported, 'value'), self::at($exported, 'errors')]);

        // the same, nested as a step: within a handler pipeline, where the value is the error
        $step = self::json(Pipeline::for(Long::class, 'Answer')->pipe($logAndKeep)->describe());
        self::assertSame(['pipeline', [], ['Long']], [self::at($step, 'stages', 0, 'kind'), self::at($step, 'stages', 0, 'value'), self::at($step, 'stages', 0, 'errors')]);

        // and as a choice of a construct used as a step, drawn as the construct itself
        $chosen = self::json(Pipeline::for(Long::class, 'Answer')->pipe(Pipeline::choose($logAndKeep))->describe());
        self::assertSame(['choose', [], ['NoneAccepted', 'Long']], [self::at($chosen, 'stages', 0, 'kind'), self::at($chosen, 'stages', 0, 'value'), self::at($chosen, 'stages', 0, 'errors')]);
    }

    public function testAPipelineAsATeeIsHeldByTheTee(): void
    {
        $notify = Pipeline::for(Word::class, 'Notify')->pipe(static fn (Word $w): string|Long => strlen($w->value) > 10 ? new Long() : "mail: $w->value");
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
        self::assertSame(['Notify', ['string']], [self::at($exported, 'stages', 0, 'pipeline', 'name'), self::at($exported, 'stages', 0, 'pipeline', 'value')]);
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
        self::assertSame('Word → Empty_|string', self::at($exported, 'stages', 0, 'title'), 'a closure is shown by its types');
        self::assertNull(self::at($exported, 'throws'));
    }

    public function testAConstructUsedAsAStepIsTheConstructItself(): void
    {
        $exported = self::json(Pipeline::for(Word::class, 'Both')
            ->pipe(Pipeline::all([
                'first' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string => $w->value),
                'second' => Pipeline::for(Word::class)->pipe(static fn (Word $w): string|Long => strlen($w->value) > 10 ? new Long() : $w->value),
            ]))
            ->describe());

        self::assertCount(1, self::list($exported, 'stages'));
        self::assertSame(['all', ['Long']], [self::at($exported, 'stages', 0, 'kind'), self::at($exported, 'stages', 0, 'errors')]);
    }

    public function testAPipelineTakingAnyTypeShowsItWithShortClassNames(): void
    {
        $count = self::json(Pipeline::for(Type::listOf(Word::class))->pipe(static fn (array $words): int => count($words))->describe());
        $check = self::json(Pipeline::for(Type::string(), 'Check')->pipe(static fn (string $s): string|Long => strlen($s) > 10 ? new Long() : $s)->describe());

        self::assertSame(['list<Word>', 'list<Word>', ['int']], [self::at($count, 'name'), self::at($count, 'inputType'), self::at($count, 'value')]);
        self::assertSame(['Check', 'string', ['string'], ['Long']], [self::at($check, 'name'), self::at($check, 'inputType'), self::at($check, 'value'), self::at($check, 'errors')]);
    }

    public function testRoutesAreAnObjectInJson(): void
    {
        $json = json_encode(Export::of(Pipeline::for(Word::class, 'Plain')->pipe(static fn (Word $w): string => $w->value)->describe()), JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"routes":{}', $json);
    }

    /** The pipeline as the viewer gets it: its JSON, read back. */
    private static function json(PipelineDescription $pipeline): mixed
    {
        return json_decode(json_encode(Export::of($pipeline), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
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
