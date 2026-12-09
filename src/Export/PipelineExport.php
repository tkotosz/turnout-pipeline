<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Export;

use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Internal\StageIds;
use Turnout\Pipeline\Internal\TypeString;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;

/**
 * A pipeline as plain data for JSON (the format `turnout.pipeline/1`): its stages with both tracks
 * worked out, so a reader (a viewer drawing it) needs no reasoning about types.
 *
 * - The document: its `format`, the pipeline's `name`, and its `version`: a hash of the rest, the
 *   same for the same pipeline, another when anything in it changes (a trace names the version it
 *   ran on).
 * - Every stage: an `id` (its position: `3`, `2.1.0`, `4.user.1`; see Internal\StageIds), its `kind`, a `title` people read, a `detail` (its class, or a closure
 *   with its file and line), its `inputType`, its `value` (the types it gives on the value track)
 *   and its `errors` (the domain errors it gives, short names), and `routes` (an object): each
 *   error → the id of the handler after it that takes it, or `out`.
 * - A handler also lists the errors it `takes`; its value goes on to the next stage of the value
 *   track, as a step's does. A pipeline used as a handler or a tee is held as `pipeline`.
 * - A nested pipeline (`pipeline`, `each`, `validateEach`) holds it as `pipeline`; `choose` holds
 *   its `choices`; `all` and `validateAll` hold their `parts`, each under its name (`name`), and
 *   give their values by name (`array{user: User, orders: Orders}`).
 * - Where a stage is written, when known: its `file` (relative to the root the export is given,
 *   `src/Users/GetUser.php`; with none, the file's name only) and `line`. A document never holds
 *   a path from the machine's root. Where things are written is left out of the `version`: moving
 *   code does not make a new version.
 * - Exceptions: a stage `breaks` when an exception in it becomes a BrokenPipe: a step, tee or
 *   error handler not marked NoThrow, or a nested pipeline or construct a BrokenPipe can leave.
 * - A pipeline a class made: that class (`madeBy`, its full name), and where its `__invoke()`
 *   is written (`file`, `line`, as a stage's).
 * - A generic step's template types (`@template T`) are bound by what the stage before gives:
 *   `@param T $in`, `@return Negotiated<T>` given a `Matched<array{}>` gives
 *   `Negotiated<Matched<array{}>>`. A name left unbound stays as written.
 * - The pipeline itself: its `name`, `inputType`, the `value` it gives (what its last stage gives,
 *   and what handlers after it recover), the `errors` that leave it (handled by none of its
 *   handlers), `throws`: the handler taking BrokenPipe, if any, and `broken`: whether a
 *   BrokenPipe can leave it.
 *
 * @phpstan-type Stage array<string, mixed>
 * @phpstan-type Exported array{name: string, inputType: string, value: list<string>, errors: list<string>, throws: ?string, broken: bool, stages: list<Stage>, madeBy?: string, file?: string, line?: int|null}
 * @phpstan-type Document array{format: string, name: string, version: string, inputType: string, value: list<string>, errors: list<string>, throws: ?string, broken: bool, stages: list<Stage>, madeBy?: string, file?: string, line?: int|null}
 */
final class PipelineExport
{
    public const string FORMAT = 'turnout.pipeline/1';

    private function __construct()
    {
    }

    /**
     * @param string|null $root the folder the stages' files are given relative to (a project's);
     *                          null: their names only
     * @return Document
     */
    public static function of(PipelineDescription $pipeline, ?string $root = null): array
    {
        $exported = self::pipeline($pipeline, null);
        $version = substr(hash('sha256', json_encode(self::located($exported, null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)), 0, 12);
        $exported = self::located($exported, rtrim($root ?? '', '/'));

        return ['format' => self::FORMAT, 'name' => $exported['name'], 'version' => $version] + $exported;
    }

    /**
     * The pipeline with its stages' files relative to the root (outside it, or with no root: the
     * file's name only); with null, without where its stages are written.
     *
     * @param Exported $exported
     * @return Exported
     */
    private static function located(array $exported, ?string $root): array
    {
        if (isset($exported['file'])) {
            if ($root === null) {
                unset($exported['file'], $exported['line']);
            } else {
                $exported['file'] = self::relative($exported['file'], $root);
            }
        }
        $exported['stages'] = array_map(static function (array $stage) use ($root): array {
            $stage = self::at($stage, $root);
            foreach (['pipeline'] as $key) {
                if (isset($stage[$key]) && is_array($stage[$key])) {
                    /** @var Exported $held */
                    $held = $stage[$key];
                    $stage[$key] = self::located($held, $root);
                }
            }
            foreach (['choices', 'parts'] as $key) {
                if (isset($stage[$key]) && is_array($stage[$key])) {
                    /** @var list<Exported&array{name?: string}> $held */
                    $held = $stage[$key];
                    $stage[$key] = array_map(static fn (array $one): array => self::located($one, $root), $held);
                }
            }

            return $stage;
        }, $exported['stages']);

        return $exported;
    }

    /**
     * @param string|null $holder where its stages are (StageIds::held()); null: the pipeline exported
     * @return Exported
     */
    private static function pipeline(PipelineDescription $pipeline, ?string $holder): array
    {
        /** @var list<array<string, mixed>&array{id: string, classes: list<string>, routes: array<string, string>, value: list<string>}> $stages */
        $stages = [];
        /** @var list<array{int, string}> $open each error still open: the index of the stage giving it, its class */
        $open = [];
        $throws = null;
        $broken = false;
        $value = [Types::short($pipeline->inputType)];
        foreach ($pipeline->steps as $index => $step) {
            $stage = self::stage($step, $holder === null ? StageIds::top($index) : StageIds::inside($holder, $index));
            if ($step->templates !== [] && ($step->kind === 'step' || $step->kind === 'tee')) {
                // a generic step: its template types bound by what it is given
                $input = Types::types($step->inputType);
                $bound = Templates::bind($step->templates, $input, $value);
                $stage['inputType'] = Templates::replaced($input, $bound);
                $stage['value'] = Templates::apply($stage['value'], $bound);
                if ($step->name === null && Types::isClosure($step->label)) {
                    $stage['title'] = Templates::replaced(Types::title($step->label, $step->inputType, $step->outputType), $bound);
                }
            }
            if ($step->kind === 'tee') {
                // a tee passes on the value it was given
                $stage['value'] = $value;
            }
            $index = count($stages);
            $value = $step->kind === 'handler' ? array_values(array_unique([...$value, ...$stage['value']])) : $stage['value'];
            if ($step->kind === 'handler') {
                $taken = Types::classes($step->inputType);
                $still = [];
                foreach ($open as [$from, $error]) {
                    if (Types::takes($taken, $error)) {
                        $stages[$from]['routes'][Types::short($error)] = $stage['id'];
                    } else {
                        $still[] = [$from, $error];
                    }
                }
                $open = $still;
                $stage['takes'] = array_map(Types::short(...), $taken === [] ? ['DomainError'] : $taken);
                if ($throws === null && in_array(BrokenPipe::class, $taken, true)) {
                    $throws = $stage['id'];
                }
                if (Types::takes($taken, BrokenPipe::class)) {
                    $broken = false;
                }
            }
            $broken = $broken || $stage['breaks'];
            $stages[] = $stage;
            foreach ($stage['classes'] as $error) {
                $open[] = [$index, $error];
            }
        }
        $left = [];
        foreach ($open as [$from, $error]) {
            $stages[$from]['routes'][Types::short($error)] = 'out';
            $left[] = $error;
        }

        $made = $pipeline->madeBy === null ? [] : array_filter(['madeBy' => $pipeline->madeBy, 'file' => $pipeline->file, 'line' => $pipeline->line], static fn (mixed $v): bool => $v !== null);

        return $made + [
            'name' => $pipeline->name,
            'inputType' => Types::short($pipeline->inputType),
            'value' => $value,
            'errors' => array_values(array_unique(array_map(Types::short(...), $left))),
            'throws' => $throws,
            'broken' => $broken,
            'stages' => array_map(static function (array $stage): array {
                unset($stage['classes']);
                // an object in JSON, also when no error leaves the stage
                $stage['routes'] = (object) $stage['routes'];

                return $stage;
            }, $stages),
        ];
    }

    /**
     * A stage with its file relative to the root (or its name only); with null, without its file
     * and line.
     *
     * @param array<string, mixed> $stage
     * @return array<string, mixed>
     */
    private static function at(array $stage, ?string $root): array
    {
        if (!isset($stage['file']) || !is_string($stage['file'])) {
            return $stage;
        }
        if ($root === null) {
            unset($stage['file'], $stage['line']);
        } else {
            $stage['file'] = self::relative($stage['file'], $root);
        }

        return $stage;
    }

    /** A file relative to the root; outside it, or with no root (''), its name only. */
    private static function relative(string $file, string $root): string
    {
        return $root !== '' && str_starts_with($file, "$root/") ? substr($file, strlen($root) + 1) : basename($file);
    }

    /**
     * One stage, with `classes`: the full classes of the errors it gives (for routing; not exported).
     *
     * @return array<string, mixed>&array{id: string, classes: list<string>, routes: array<string, string>, value: list<string>, breaks: bool}
     */
    private static function stage(StepDescription $step, string $id): array
    {
        $stage = [
            'id' => $id,
            'kind' => $step->kind,
            // the name it was given, or its class, or (a closure) its types
            'title' => $step->name ?? Types::title($step->label, $step->inputType, $step->outputType),
            'detail' => $step->label,
            'inputType' => Types::types($step->inputType),
            'value' => array_map(Types::short(...), Types::valuesOf($step->outputType)),
            'errors' => [],
            'routes' => [],
            'classes' => Types::errorsOf($step->outputType),
            // a step, tee or handler: its exception becomes a BrokenPipe, unless it is marked NoThrow
            'breaks' => !$step->noThrow,
        ];
        if ($step->effects !== []) {
            // marked #[Effects]: the effects it yields, by short name
            $stage['effects'] = array_values(array_unique(array_map(Types::short(...), $step->effects)));
        }
        if ($step->file !== null) {
            // absolute here: of() makes it relative, and leaves it out of the version
            $stage['file'] = $step->file;
            $stage['line'] = $step->line;
        }
        /** @var list<Exported> $inside the pipelines it holds, exported */
        $inside = [];
        switch ($step->kind) {
            case 'tee':
                $nested = $step->holds[0] ?? null;
                if ($nested === null) {
                    break;
                }
                // a pipeline as a tee: the tee passes its own value on; the errors the pipeline
                // can end with go on the error track (a domain error on its value track too)
                $inside[] = $stage['pipeline'] = self::pipeline($nested, StageIds::held($id, 0));
                $stage['title'] = $step->name ?? $nested->name;
                [, $given] = self::sorted($stage['pipeline']['value'], $nested);
                $stage['classes'] = array_values(array_unique([...self::left($nested), ...$given]));
                break;
            case 'handler':
                $nested = $step->holds[0] ?? null;
                if ($nested === null) {
                    break;
                }
                // a pipeline as a handler: it gives what its pipeline ends with, sorted by type
                $inside[] = $stage['pipeline'] = self::pipeline($nested, StageIds::held($id, 0));
                $stage['title'] = $step->name ?? $nested->name;
                [$stage['value'], $given] = self::sorted($stage['pipeline']['value'], $nested);
                $stage['classes'] = array_values(array_unique([...self::left($nested), ...$given]));
                break;
            case 'pipeline':
                $nested = $step->holds[0] ?? throw new \LogicException('no pipeline');
                $only = StageIds::constructUsedAsStep($step);
                if ($only !== null) {
                    // a construct used as a step: the construct itself, under the step's id, what
                    // it gives sorted as a nested pipeline's is
                    $construct = self::stage($only, $id);
                    [$construct['value'], $given] = self::sorted($construct['value'], $nested);
                    $construct['classes'] = array_values(array_unique([...$construct['classes'], ...$given]));
                    $construct['errors'] = array_map(Types::short(...), $construct['classes']);

                    return $construct;
                }
                // a pipeline as a step: it gives what it ends with, sorted by type
                $inside[] = $stage['pipeline'] = self::pipeline($nested, StageIds::held($id, 0));
                $stage['title'] = $step->name ?? $nested->name;
                [$stage['value'], $given] = self::sorted($stage['pipeline']['value'], $nested);
                $stage['classes'] = array_values(array_unique([...self::left($nested), ...$given]));
                break;
            case 'each':
            case 'validateEach':
                $nested = $step->holds[0] ?? throw new \LogicException('no pipeline');
                $stage['title'] = ($step->kind === 'each' ? 'each ' : 'validate each ') . $nested->name;
                $inside[] = $stage['pipeline'] = self::pipeline($nested, StageIds::held($id, 0));
                $stage['value'] = array_map(static fn (string $item): string => "list<$item>", $stage['pipeline']['value']);
                $stage['classes'] = $step->kind === 'each' ? self::left($nested) : self::collected(self::left($nested));
                break;
            case 'choose':
                $inside = $stage['choices'] = array_map(static fn (int|string $key, PipelineDescription $choice): array => self::pipeline($choice, StageIds::held($id, $key)), array_keys($step->holds), array_values($step->holds));
                $stage['value'] = array_values(array_unique(array_merge(...array_map(static fn (array $choice): array => $choice['value'], $stage['choices']))));
                $errors = [];
                foreach ($step->holds as $choice) {
                    $errors = [...$errors, ...array_filter(self::left($choice), static fn (string $e): bool => !is_a($e, NotAccepted::class, true))];
                }
                $stage['classes'] = array_values(array_unique([...$errors, NoneAccepted::class]));
                break;
            case 'all':
            case 'validateAll':
                $stage['title'] = $step->kind === 'all' ? 'all' : 'validate all';
                // each part under its name; their values go on by name
                $inside = $stage['parts'] = [];
                $shape = [];
                foreach ($step->holds as $name => $part) {
                    $exported = ['name' => (string) $name] + self::pipeline($part, StageIds::held($id, $name));
                    $inside[] = $stage['parts'][] = $exported;
                    $shape[] = "$name: " . (implode('|', $exported['value']) ?: 'mixed');
                }
                $stage['value'] = ['array{' . implode(', ', $shape) . '}'];
                $errors = [];
                foreach ($step->holds as $part) {
                    $errors = [...$errors, ...self::left($part)];
                }
                $stage['classes'] = array_values(array_unique($step->kind === 'all' ? $errors : self::collected($errors)));
                break;
        }
        if ($inside !== []) {
            // what it holds decides: a BrokenPipe leaving one of them
            $stage['breaks'] = false;
            foreach ($inside as $held) {
                $stage['breaks'] = $stage['breaks'] || $held['broken'];
            }
        }
        $stage['errors'] = array_map(Types::short(...), $stage['classes']);

        return $stage;
    }

    /**
     * The errors that leave a pipeline: given by its stages, taken by none of its handlers.
     *
     * @return list<string>
     */
    private static function left(PipelineDescription $pipeline): array
    {
        $exported = self::pipeline($pipeline, null);
        $classes = self::errorClasses($pipeline);
        $known = [NoneAccepted::class, NotAccepted::class, Invalid::class, BrokenPipe::class];
        foreach ($known as $class) {
            $classes[Types::short($class)] ??= $class;
        }

        return array_map(static fn (string $short): string => $classes[$short] ?? $short, $exported['errors']);
    }

    /**
     * The domain error classes a pipeline's steps give, and the steps of the pipelines it holds,
     * by short name: an error given inside a construct leaves it under its own class.
     *
     * @param array<string, string> $classes
     * @return array<string, string>
     */
    private static function errorClasses(PipelineDescription $pipeline, array $classes = []): array
    {
        foreach ($pipeline->steps as $step) {
            foreach (Types::errorsOf($step->outputType) as $class) {
                $classes[Types::short($class)] = $class;
            }
            foreach ($step->holds as $held) {
                $classes = self::errorClasses($held, $classes);
            }
        }

        return $classes;
    }

    /**
     * What a pipeline nested as a step or a handler ends with, sorted by type as a step's result
     * is: a domain error on its value track (a handler pipeline giving back the error it took)
     * goes on the error track.
     *
     * @param list<string> $value the types it ends with, short names
     * @return array{list<string>, list<string>} the values, and the domain error classes
     */
    private static function sorted(array $value, PipelineDescription $nested): array
    {
        $inputs = self::inputClasses($nested);
        $values = [];
        $errors = [];
        foreach ($value as $type) {
            $parts = TypeString::split($type);
            $rest = [];
            foreach ($parts as $part) {
                $class = $inputs[$part] ?? null;
                if ($class !== null && is_a($class, DomainError::class, true)) {
                    $errors[] = $class;
                } else {
                    $rest[] = $part;
                }
            }
            if ($rest !== []) {
                $values[] = count($rest) === count($parts) ? $type : implode('|', $rest);
            }
        }

        return [$values, $errors];
    }

    /**
     * The classes a pipeline and the pipelines it holds take, by short name: a value is a domain
     * error only where a pipeline's input is one (a handler pipeline starts from the error it takes).
     *
     * @return array<string, string>
     */
    private static function inputClasses(PipelineDescription $pipeline): array
    {
        $classes = [];
        foreach (Types::classes($pipeline->inputType) as $class) {
            $classes[Types::short($class)] = $class;
        }
        foreach ($pipeline->steps as $step) {
            foreach ($step->holds as $held) {
                $classes += self::inputClasses($held);
            }
        }

        return $classes;
    }

    /**
     * The errors of validation: the domain errors come together as one Invalid; a BrokenPipe stays.
     *
     * @param list<string> $errors
     * @return list<string>
     */
    private static function collected(array $errors): array
    {
        return array_values(array_unique(array_map(static fn (string $e): string => is_a($e, BrokenPipe::class, true) ? $e : Invalid::class, $errors)));
    }
}
