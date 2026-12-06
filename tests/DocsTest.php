<?php

declare(strict_types=1);

namespace Pipeline\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The documentation, kept true: every ```php block of README.md and docs/*.md is a complete file
 * that runs (exit 0, nothing on stderr) and that PHPStan, with the extension, accepts at level
 * max. A ```text block right after it is what it prints. A block whose first comment is
 * `// PHPStan: <message>` shows an error: PHPStan must report that message on it.
 */
final class DocsTest extends TestCase
{
    private const string FOLDER = 'var/docs';

    /** @var array<string, list<string>>|null PHPStan's messages by file, analysed once */
    private static ?array $reported = null;

    /** @return iterable<string, array{string, string, ?string}> each block: its file, its code, the output it shows */
    public static function blocks(): iterable
    {
        $root = dirname(__DIR__);
        foreach ([$root . '/README.md', ...glob($root . '/docs/*.md') ?: []] as $page) {
            preg_match_all('/```php\n(.*?)```(?:\s*```text\n(.*?)```)?/s', (string) file_get_contents($page), $found, PREG_SET_ORDER);
            foreach ($found as $index => $block) {
                $name = basename($page, '.md') . '-' . ($index + 1);
                yield $name => [$name, $block[1], isset($block[2]) && $block[2] !== '' ? $block[2] : null];
            }
        }
    }

    #[DataProvider('blocks')]
    public function testTheBlockRunsAndPHPStanAcceptsIt(string $name, string $code, ?string $output): void
    {
        self::assertStringStartsWith("<?php\n", $code, 'a block is a complete file');
        $file = self::file($name);

        $process = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        self::assertSame([0, ''], [$exit, $stderr], "$name runs: $stdout");
        if ($output !== null) {
            self::assertSame(trim($output), trim($stdout), "$name prints what the docs show");
        }
        $expected = preg_match('#^// PHPStan: (.+)$#m', $code, $match) === 1 ? $match[1] : null;
        $reported = self::reported()[realpath($file)] ?? [];
        if ($expected === null) {
            self::assertSame([], $reported, "PHPStan accepts $name");
        } else {
            self::assertNotEmpty(array_filter($reported, static fn (string $message): bool => str_contains($message, $expected)), "PHPStan reports on $name: $expected; it reported: " . implode(' / ', $reported));
        }
    }

    /** The block as a file: in a namespace of its own, so blocks analysed together do not clash. */
    private static function file(string $name): string
    {
        $root = dirname(__DIR__);
        $file = "$root/" . self::FOLDER . "/$name.php";
        if (!is_file($file)) {
            self::write();
        }

        return $file;
    }

    private static function write(): void
    {
        $root = dirname(__DIR__);
        if (!is_dir("$root/" . self::FOLDER)) {
            mkdir("$root/" . self::FOLDER, 0o777, true);
        }
        array_map(unlink(...), glob("$root/" . self::FOLDER . '/*.php') ?: []);
        foreach (self::blocks() as [$name, $code]) {
            $namespace = 'Docs\\' . str_replace(['-', '.'], '_', ucfirst($name));
            $code = str_contains($code, "\nnamespace ")
                ? $code
                : (string) preg_replace('/^(<\?php\n(?:\s*declare\(strict_types=1\);\n)?)/', "$1\nnamespace $namespace;\n", $code, 1);
            file_put_contents("$root/" . self::FOLDER . "/$name.php", $code);
        }
    }

    /** @return array<string, list<string>> */
    private static function reported(): array
    {
        if (self::$reported !== null) {
            return self::$reported;
        }
        $root = dirname(__DIR__);
        self::write();
        $command = sprintf(
            'cd %1$s && vendor/bin/phpstan clear-result-cache -c tests/docs.neon >/dev/null 2>&1; vendor/bin/phpstan analyse --no-progress --error-format=json -c tests/docs.neon %2$s 2>/dev/null',
            escapeshellarg($root),
            escapeshellarg(self::FOLDER),
        );
        $output = json_decode((string) shell_exec($command), true);
        self::assertIsArray($output, 'PHPStan ran');
        self::assertSame([], $output['errors'] ?? null, 'PHPStan itself had no errors');
        self::assertIsArray($output['files']);
        $reported = [];
        foreach ($output['files'] as $file => $result) {
            self::assertIsArray($result);
            self::assertIsArray($result['messages']);
            $reported[(string) $file] = array_values(array_map(static fn (mixed $m): string => is_array($m) && is_string($m['message'] ?? null) ? $m['message'] : '', $result['messages']));
        }

        return self::$reported = $reported;
    }
}
