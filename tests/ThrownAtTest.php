<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use Closure;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Trace\Recorder;
use Turnout\Pipeline\Trace\Summary;

/** Where a run threw: the place an exception was thrown, kept in its trace. */
final class ThrownAtTest extends TestCase
{
    /** @var list<string> the projects made, removed after each test */
    private array $projects = [];

    protected function tearDown(): void
    {
        foreach ($this->projects as $project) {
            exec('rm -rf ' . escapeshellarg($project));
        }
    }

    public function testWhereAStepThrewIsKeptWithoutTheValues(): void
    {
        $line = __LINE__ + 3;
        $pipeline = Pipeline::for(Word::class, 'Store')
            ->pipe(static function (Word $w): string {
                throw new RuntimeException('the store is down: ' . $w->value);
            })
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');
        $recorder = new Recorder($pipeline);

        $trace = $recorder->trace(new Word('ada'), $pipeline->run(new Word('ada'), $recorder));
        Documents::assertValid($trace);

        $at = ['file' => __FILE__, 'line' => $line];
        $thrown = array_values(array_filter($trace['events'], static fn (array $e): bool => isset($e['value']['at'])));
        self::assertSame(
            [
                ['0', 'failed', ['type' => 'RuntimeException', 'at' => $at]],
                ['1', 'in', ['type' => 'BrokenPipe: RuntimeException', 'error' => true, 'broken' => true, 'at' => $at]],
            ],
            array_map(static fn (array $e): array => [$e['stage'], $e['event'], $e['value']], $thrown),
            'the place, never the message: values are not kept',
        );
    }

    public function testWhereAnExceptionLeavingTheRunWasThrownIsKept(): void
    {
        $exception = new LogicException('the claim was wrong');
        $line = __LINE__ - 1;
        $pipeline = Pipeline::for(Word::class, 'Wrong claim')
            // @phpstan-ignore noThrow.arrowFunction (a wrong claim, on purpose)
            ->pipe(#[NoThrow] static fn (Word $w): string => throw $exception)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');
        $recorder = new Recorder($pipeline, values: true);

        try {
            $pipeline->run(new Word('x'), $recorder);
            self::fail('thrown on');
        } catch (LogicException $thrown) {
            $trace = $recorder->thrown(new Word('x'), $thrown);
        }
        Documents::assertValid($trace);

        self::assertSame(['file' => __FILE__, 'line' => $line], $trace['result']['at'] ?? null);
        self::assertSame('the claim was wrong', $trace['result']['text'] ?? null, 'the message with the values');
    }

    public function testThrownInAPackageItSaysWhereTheProjectCalledIt(): void
    {
        $project = $this->project();
        $call = self::calling($project);
        $recorder = self::recorded($call, $project);

        self::assertSame(
            [
                'file' => 'vendor/acme/store/src/Store.php',
                'line' => 11,
                'from' => ['file' => 'src/Save.php', 'line' => 9],
            ],
            self::thrownAt($recorder),
        );
    }

    public function testWithoutARootTheFilesAreAsPhpGaveThem(): void
    {
        $project = $this->project();
        $call = self::calling($project);
        $recorder = self::recorded($call);

        self::assertSame(
            [
                'file' => "$project/vendor/acme/store/src/Store.php",
                'line' => 11,
                'from' => ['file' => "$project/src/Save.php", 'line' => 9],
            ],
            self::thrownAt($recorder),
        );
    }

    public function testAPlaceOutsideTheProjectIsLeftOut(): void
    {
        $elsewhere = $this->project();
        $call = self::calling($elsewhere);
        $recorder = self::recorded($call, $this->project());

        self::assertNull(self::thrownAt($recorder), 'never a path from the machine\'s root');
    }

    public function testThrownInThePackageWithNoCallerInTheProjectItHasNoFrom(): void
    {
        $project = $this->project();
        $line = __LINE__ + 1;
        $exception = new RuntimeException('down');

        // thrown in this repository, seen from a project that has it in its vendor/
        self::assertSame(
            ['type' => 'RuntimeException', 'at' => ['file' => __FILE__, 'line' => $line]],
            new Summary()->of($exception),
        );
        mkdir("$project/vendor/acme", 0o777, true);
        symlink(dirname(__DIR__), "$project/vendor/acme/here");
        file_put_contents("$project/vendor/composer/installed.json", (string) json_encode(['packages' => [
            ['name' => 'acme/here', 'install-path' => '../acme/here'],
        ]]));
        $at = new Summary(root: $project)->of($exception)['at'] ?? [];

        self::assertSame('vendor/acme/here/tests/ThrownAtTest.php', $at['file'] ?? null);
        self::assertArrayNotHasKey('from', $at, 'PHPUnit\'s frames are in vendor/ too: none outside it');
    }

    /** A project folder with an empty `vendor/composer/installed.json`. */
    private function project(): string
    {
        $project = sys_get_temp_dir() . '/turnout-thrown-' . bin2hex(random_bytes(4));
        mkdir("$project/vendor/composer", 0o777, true);
        file_put_contents("$project/vendor/composer/installed.json", '{"packages": []}');
        $this->projects[] = $project;

        return $project;
    }

    /**
     * The project's own code (`src/Save.php`, line 9) calling a package (`vendor/acme/store`) that
     * throws (line 11): a function of a namespace of its own, so each test loads its own.
     *
     * @return Closure(Word): string
     */
    private static function calling(string $project): Closure
    {
        $namespace = 'ThrownAt' . bin2hex(random_bytes(4));
        mkdir("$project/vendor/acme/store/src", 0o777, true);
        mkdir("$project/src");
        file_put_contents("$project/vendor/acme/store/src/Store.php", <<<PHP
            <?php

            namespace $namespace;

            use RuntimeException;

            final class Store
            {
                public static function save(string \$name): string
                {
                    throw new RuntimeException("cannot save \$name");
                }
            }
            PHP);
        file_put_contents("$project/src/Save.php", <<<PHP
            <?php

            namespace $namespace;

            final class Save
            {
                public static function word(string \$word): string
                {
                    return Store::save(\$word);
                }
            }
            PHP);
        require "$project/vendor/acme/store/src/Store.php";
        require "$project/src/Save.php";
        $save = "$namespace\\Save::word";
        self::assertIsCallable($save);

        return static function (Word $w) use ($save): string {
            $saved = $save($w->value);

            return is_string($saved) ? $saved : '';
        };
    }

    /** @param Closure(Word): string $step */
    private static function recorded(Closure $step, ?string $root = null): Recorder
    {
        $pipeline = Pipeline::for(Word::class, 'Save')
            ->pipe($step)
            ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');
        $recorder = new Recorder($pipeline, root: $root);
        $pipeline->run(new Word('ada'), $recorder);

        return $recorder;
    }

    /** @return array<string, mixed>|null where the exception of the run's first `failed` event was thrown */
    private static function thrownAt(Recorder $recorder): ?array
    {
        $trace = $recorder->trace(new Word('ada'), 'broken');
        Documents::assertValid($trace);
        foreach ($trace['events'] as $event) {
            if ($event['event'] === 'failed') {
                return $event['value']['at'] ?? null;
            }
        }

        return null;
    }
}
