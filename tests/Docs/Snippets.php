<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Docs;

use RuntimeException;

/**
 * The code of the documentation: every ```php block of README.md and docs/*.md, written as files
 * (each in a namespace of its own) to var/docs/, with the output a ```text block right after it
 * shows.
 *
 * A block drawn in the docs says so in an HTML comment right above it (hidden from readers):
 * `<!-- Viewer: <image> $pipeline -->`, or with the chips to open first,
 * `<!-- Viewer: <image> $pipeline › choose -->`. Those pipelines are written as
 * documents to var/docs/pipelines/ (named after their picture, for the viewer to be started on),
 * and listed in var/docs/shots.json (for the viewer's screenshots), so a picture is always of the
 * code it sits under.
 */
final class Snippets
{
    public const string FOLDER = 'var/docs';

    /**
     * @return list<array{
     *     name: string,
     *     page: string,
     *     code: string,
     *     output: ?string,
     *     shot: ?array{image: string, variable: string, path: list<string>},
     * }>
     */
    public static function all(): array
    {
        $root = dirname(__DIR__, 2);
        $snippets = [];
        foreach ([$root . '/README.md', ...glob($root . '/docs/*.md') ?: []] as $page) {
            preg_match_all(
                '/(?:<!-- Viewer: ([^\n]+) -->\n)?```php\n(.*?)```(?:\s*```text\n(.*?)```)?/s',
                (string) file_get_contents($page),
                $found,
                PREG_SET_ORDER,
            );
            foreach ($found as $index => $block) {
                $shot = null;
                if ($block[1] !== '' && preg_match('#^(\S+) \$(\w+)((?: › [^›]+)*)$#u', $block[1], $viewer) === 1) {
                    $path = array_values(array_filter(array_map(trim(...), explode('›', $viewer[3]))));
                    $shot = ['image' => $viewer[1], 'variable' => $viewer[2], 'path' => $path];
                }
                $snippets[] = [
                    'name' => basename($page, '.md') . '-' . ($index + 1),
                    'page' => $page,
                    'code' => $block[2],
                    'output' => isset($block[3]) && $block[3] !== '' ? $block[3] : null,
                    'shot' => $shot,
                ];
            }
        }

        return $snippets;
    }

    /** Writes every snippet as a file, the pipelines to draw as documents, and the screenshots to take. */
    public static function write(): void
    {
        $folder = dirname(__DIR__, 2) . '/' . self::FOLDER;
        if (!is_dir("$folder/pipelines")) {
            mkdir("$folder/pipelines", 0o777, true);
        }
        array_map(
            unlink(...),
            [
                ...glob("$folder/*.php") ?: [],
                ...glob("$folder/*.json") ?: [],
                ...glob("$folder/pipelines/*.json") ?: [],
            ],
        );
        $drawn = [];
        foreach (self::all() as $snippet) {
            $namespace = 'Docs\\' . str_replace(['-', '.'], '_', ucfirst($snippet['name']));
            $code = str_contains($snippet['code'], "\nnamespace ")
                ? $snippet['code']
                : (string) preg_replace(
                    '/^(<\?php\n(?:\s*declare\(strict_types=1\);\n)?)/',
                    "$1\nnamespace $namespace;\n",
                    $snippet['code'],
                    1,
                );
            file_put_contents("$folder/{$snippet['name']}.php", $code);
            if ($snippet['shot'] !== null) {
                $drawn[] = ['file' => "{$snippet['name']}.php", ...$snippet['shot']];
            }
        }
        // the pipelines are built by running their snippets: in a process of their own, as the
        // snippets declare classes (a second run in this one would declare them again)
        $list = var_export(
            array_map(static fn (array $shot): array => [$shot['image'], $shot['file'], $shot['variable']], $drawn),
            true,
        );
        file_put_contents("$folder/documents.php", <<<PHP
            <?php

            declare(strict_types=1);

            use Turnout\\Pipeline\\Export\\PipelineExport;
            use Turnout\\Pipeline\\Pipeline;

            // Writes the pipelines the docs draw as documents, each named after its picture, from the
            // snippet it sits under, run as the snippet runs (what it prints is dropped). Written and
            // run by the docs test.

            require dirname(__DIR__, 2) . '/vendor/autoload.php';

            foreach ($list as [\$image, \$file, \$variable]) {
                \$pipeline = (static function () use (\$file, \$variable): mixed {
                    ob_start();
                    try {
                        require __DIR__ . '/' . \$file;
                    } finally {
                        ob_end_clean();
                    }

                    return get_defined_vars()[\$variable] ?? null;
                })();
                if (!\$pipeline instanceof Pipeline) {
                    fwrite(STDERR, "\$file: no pipeline in \$\$variable\\n");
                    exit(1);
                }
                \$document = PipelineExport::of(\$pipeline->named(\$image)->describe());
                file_put_contents(
                    __DIR__ . "/pipelines/\$image.json",
                    json_encode(
                        \$document,
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                    ) . "\\n",
                );
            }
            PHP);
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$folder/documents.php") . ' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new RuntimeException(
                'The docs pictures\' pipelines could not be written: ' . implode("\n", $output),
            );
        }
        file_put_contents(
            "$folder/shots.json",
            json_encode(
                array_map(
                    static fn (array $shot): array => ['image' => $shot['image'], 'path' => $shot['path']],
                    $drawn,
                ),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
            ) . "\n",
        );
    }
}
