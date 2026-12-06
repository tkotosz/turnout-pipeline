<?php

declare(strict_types=1);

namespace Pipeline\Picture;

use Pipeline\BrokenPipe;
use Pipeline\Description\PipelineDescription;
use Pipeline\Description\StepDescription;
use Pipeline\Invalid;
use Pipeline\NoneAccepted;
use Pipeline\NotAccepted;

/**
 * A pipeline for the viewer, as plain data (JSON): its stages with both tracks worked out, so the
 * viewer draws without reasoning about types.
 *
 * - Every stage: an `id`, its `kind`, a `title` people read, a `detail` (its class, or a closure
 *   with its file and line), its `input`, its `value` (the types it gives on the value track) and
 *   its `errors` (the domain errors it gives, short names), and `routes` (an object): each error →
 *   the id of the handler after it that takes it, or `out`.
 * - A handler also lists the errors it `takes`; its value goes on to the next stage of the value
 *   track, as a step's does. A pipeline used as a handler holds it as `pipeline`.
 * - A nested pipeline (`pipeline`, `each`, `validateEach`) holds it as `pipeline`; `choose` holds
 *   its `choices`; `all` and `validateAll` hold their `parts` and the `combine` stage (its title,
 *   detail, value and own errors).
 * - Exceptions: a stage `breaks` when an exception in it becomes a BrokenPipe: a step, tee,
 *   combining function or error handler not marked NoThrow, or a nested pipeline or construct a
 *   BrokenPipe can leave.
 * - The pipeline itself: its `name`, `input`, the `value` it gives (what its last stage gives,
 *   and what handlers after it recover), the `errors` that leave it (handled by none of its
 *   handlers), `throws`: the handler taking BrokenPipe, if any, and `broken`: whether a
 *   BrokenPipe can leave it.
 *
 * @phpstan-type Stage array<string, mixed>
 * @phpstan-type Exported array{name: string, input: string, value: list<string>, errors: list<string>, throws: ?string, broken: bool, stages: list<Stage>}
 */
final class Export
{
    private int $next = 0;

    /** @var list<int> the descriptions from the root to the stage being exported (their object ids) */
    private array $path = [];

    /** @var array<string, string> each stage's chain of descriptions (`12/40/41`) → its id */
    private array $keys = [];

    private function __construct()
    {
    }

    /** @return Exported */
    public static function of(PipelineDescription $pipeline): array
    {
        return new self()->pipeline($pipeline);
    }

    /**
     * The id `of()` gives each stage, by the chain of description objects from the root to it,
     * object ids joined with `/`. Within the process describing the pipeline, an observer keeping
     * the same chain while the pipeline runs (started: in, gave or failed: out) finds the stage
     * of every event, also of a pipeline used in two places.
     *
     * @return array<string, string>
     */
    public static function keys(PipelineDescription $pipeline): array
    {
        $export = new self();
        $export->pipeline($pipeline);

        return $export->keys;
    }

    /** @return Exported */
    private function pipeline(PipelineDescription $pipeline): array
    {
        /** @var list<array<string, mixed>&array{id: string, classes: list<string>, routes: array<string, string>, value: list<string>}> $stages */
        $stages = [];
        /** @var list<array{int, string}> $open each error still open: the index of the stage giving it, its class */
        $open = [];
        $throws = null;
        $broken = false;
        $value = [Types::short($pipeline->input)];
        foreach ($pipeline->steps as $step) {
            $stage = $this->stage($step);
            if ($step->kind === 'tee') {
                // a tee passes on the value it was given
                $stage['value'] = $value;
            }
            $index = count($stages);
            $value = $step->kind === 'handler' ? array_values(array_unique([...$value, ...$stage['value']])) : $stage['value'];
            if ($step->kind === 'handler') {
                $taken = Types::classes($step->input);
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

        return [
            'name' => $pipeline->name,
            'input' => Types::short($pipeline->input),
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
     * One stage, with `classes`: the full classes of the errors it gives (for routing; not exported).
     *
     * @return array<string, mixed>&array{id: string, classes: list<string>, routes: array<string, string>, value: list<string>, breaks: bool}
     */
    private function stage(StepDescription $step): array
    {
        $this->path[] = spl_object_id($step);
        try {
            $stage = $this->stageOf($step);
        } finally {
            array_pop($this->path);
        }

        return $stage;
    }

    /**
     * @return array<string, mixed>&array{id: string, classes: list<string>, routes: array<string, string>, value: list<string>, breaks: bool}
     */
    private function stageOf(StepDescription $step): array
    {
        $stage = [
            'id' => 's' . $this->next++,
            'kind' => $step->kind,
            // the name it was given, or its class, or (a closure) its types
            'title' => $step->name ?? Types::title($step->label, $step->input, $step->output),
            'detail' => $step->label,
            'input' => Types::types($step->input),
            'value' => array_map(Types::short(...), Types::valuesOf($step->output)),
            'errors' => [],
            'routes' => [],
            'classes' => Types::errorsOf($step->output),
            // a step, tee or handler: its exception becomes a BrokenPipe, unless it is marked NoThrow
            'breaks' => !$step->noThrow,
        ];
        /** @var list<Exported> $inside the pipelines it holds, exported */
        $inside = [];
        switch ($step->kind) {
            case 'handler':
                $nested = $step->holds[0] ?? null;
                if ($nested === null) {
                    break;
                }
                // a pipeline as a handler: it gives what its pipeline gives
                $inside[] = $stage['pipeline'] = $this->pipeline($nested);
                $stage['title'] = $step->name ?? $nested->name;
                $stage['value'] = $stage['pipeline']['value'];
                $stage['classes'] = self::left($nested);
                break;
            case 'pipeline':
                $nested = $step->holds[0] ?? throw new \LogicException('no pipeline');
                $only = count($nested->steps) === 1 ? $nested->steps[0] : null;
                if ($only !== null && in_array($only->kind, ['choose', 'all', 'validateAll', 'each', 'validateEach'], true)) {
                    // a construct used as a step: the construct itself
                    return $this->stage($only);
                }
                $inside[] = $stage['pipeline'] = $this->pipeline($nested);
                $stage['title'] = $step->name ?? $nested->name;
                $stage['value'] = $stage['pipeline']['value'];
                $stage['classes'] = self::left($nested);
                break;
            case 'each':
            case 'validateEach':
                $nested = $step->holds[0] ?? throw new \LogicException('no pipeline');
                $stage['title'] = ($step->kind === 'each' ? 'each ' : 'validate each ') . $nested->name;
                $inside[] = $stage['pipeline'] = $this->pipeline($nested);
                $stage['value'] = array_map(static fn (string $item): string => "list<$item>", $stage['pipeline']['value']);
                $stage['classes'] = $step->kind === 'each' ? self::left($nested) : self::collected(self::left($nested));
                break;
            case 'choose':
                $inside = $stage['choices'] = array_map($this->pipeline(...), array_values($step->holds));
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
                $inside = $stage['parts'] = array_map($this->pipeline(...), array_values($step->holds));
                $stage['combine'] = [
                    'title' => $step->name ?? (Types::isClosure($step->label) ? 'into ' . Types::types($step->output) : Types::short($step->label)),
                    'detail' => $step->label,
                    'value' => array_map(Types::short(...), Types::valuesOf($step->output)),
                    'errors' => array_map(Types::short(...), Types::errorsOf($step->output)),
                    'breaks' => !$step->noThrow,
                ];
                $errors = [];
                foreach ($step->holds as $part) {
                    $errors = [...$errors, ...self::left($part)];
                }
                $errors = $step->kind === 'all' ? $errors : self::collected($errors);
                $stage['classes'] = array_values(array_unique([...$errors, ...Types::errorsOf($step->output)]));
                break;
        }
        if ($inside !== []) {
            // what it holds decides: a BrokenPipe leaving one of them (or the combining function's)
            $stage['breaks'] = ($step->kind === 'all' || $step->kind === 'validateAll') && !$step->noThrow;
            foreach ($inside as $held) {
                $stage['breaks'] = $stage['breaks'] || $held['broken'];
            }
        }
        $stage['errors'] = array_map(Types::short(...), $stage['classes']);
        $this->keys[implode('/', $this->path)] = $stage['id'];

        return $stage;
    }

    /**
     * The errors that leave a pipeline: given by its stages, taken by none of its handlers.
     *
     * @return list<string>
     */
    private static function left(PipelineDescription $pipeline): array
    {
        $exported = new self()->pipeline($pipeline);
        $classes = [];
        foreach ($pipeline->steps as $step) {
            foreach (Types::errorsOf($step->output) as $class) {
                $classes[Types::short($class)] = $class;
            }
        }
        $known = [NoneAccepted::class, NotAccepted::class, Invalid::class, BrokenPipe::class];
        foreach ($known as $class) {
            $classes[Types::short($class)] ??= $class;
        }

        return array_map(static fn (string $short): string => $classes[$short] ?? $short, $exported['errors']);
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
