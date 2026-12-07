<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Docs;

/**
 * The code of the documentation: every ```php block of README.md and docs/*.md, written as files
 * (each in a namespace of its own) to var/docs/, with the output a ```text block right after it
 * shows.
 *
 * A block drawn in the docs says so in a comment: `// Viewer: <image> $pipeline`, or with the
 * chips to open first, `// Viewer: <image> $pipeline › choose`. Those are listed in
 * var/docs/pipelines.php (for `turnout view`) and var/docs/shots.json (for the viewer's
 * screenshots), so a picture is always of the code it sits under.
 */
final class Snippets
{
    public const string FOLDER = 'var/docs';

    /** @return list<array{name: string, page: string, code: string, output: ?string, shot: ?array{image: string, variable: string, path: list<string>}}> */
    public static function all(): array
    {
        $root = dirname(__DIR__, 2);
        $snippets = [];
        foreach ([$root . '/README.md', ...glob($root . '/docs/*.md') ?: []] as $page) {
            preg_match_all('/```php\n(.*?)```(?:\s*```text\n(.*?)```)?/s', (string) file_get_contents($page), $found, PREG_SET_ORDER);
            foreach ($found as $index => $block) {
                $shot = null;
                if (preg_match('#^// Viewer: (\S+) \$(\w+)((?: › [^\n›]+)*)$#mu', $block[1], $viewer) === 1) {
                    $path = array_values(array_filter(array_map(trim(...), explode('›', $viewer[3]))));
                    $shot = ['image' => $viewer[1], 'variable' => $viewer[2], 'path' => $path];
                }
                $snippets[] = [
                    'name' => basename($page, '.md') . '-' . ($index + 1),
                    'page' => $page,
                    'code' => $block[1],
                    'output' => isset($block[2]) && $block[2] !== '' ? $block[2] : null,
                    'shot' => $shot,
                ];
            }
        }

        return $snippets;
    }

    /** Writes every snippet as a file, the pipelines to draw, and the screenshots to take. */
    public static function write(): void
    {
        $folder = dirname(__DIR__, 2) . '/' . self::FOLDER;
        if (!is_dir($folder)) {
            mkdir($folder, 0o777, true);
        }
        array_map(unlink(...), [...glob("$folder/*.php") ?: [], ...glob("$folder/*.json") ?: []]);
        $drawn = [];
        foreach (self::all() as $snippet) {
            $namespace = 'Docs\\' . str_replace(['-', '.'], '_', ucfirst($snippet['name']));
            $code = str_contains($snippet['code'], "\nnamespace ")
                ? $snippet['code']
                : (string) preg_replace('/^(<\?php\n(?:\s*declare\(strict_types=1\);\n)?)/', "$1\nnamespace $namespace;\n", $snippet['code'], 1);
            file_put_contents("$folder/{$snippet['name']}.php", $code);
            if ($snippet['shot'] !== null) {
                $drawn[] = ['file' => "{$snippet['name']}.php", ...$snippet['shot']];
            }
        }
        $list = var_export(array_map(static fn (array $shot): array => [$shot['image'], $shot['file'], $shot['variable']], $drawn), true);
        file_put_contents("$folder/pipelines.php", <<<PHP
            <?php

            declare(strict_types=1);

            // The pipelines the docs draw, by the name of their picture: each from the snippet it sits
            // under, run as the snippet runs (what it prints is dropped). Written by the docs test.

            \$pipelines = [];
            foreach ($list as [\$image, \$file, \$variable]) {
                \$pipelines[\$image] = (static function () use (\$file, \$variable): mixed {
                    ob_start();
                    try {
                        require __DIR__ . '/' . \$file;
                    } finally {
                        ob_end_clean();
                    }

                    return \$\$variable;
                })();
            }

            return \$pipelines;
            PHP);
        file_put_contents("$folder/shots.json", json_encode(array_map(static fn (array $shot): array => ['image' => $shot['image'], 'path' => $shot['path']], $drawn), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    }
}
