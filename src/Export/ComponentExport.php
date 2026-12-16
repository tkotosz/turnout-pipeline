<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Export;

use Turnout\Pipeline\Description\ComponentDescription;

/**
 * A class to build pipelines with, on its own, as plain data for JSON, in the words of a
 * `turnout.pipeline/1` stage: what a tool planning pipelines lists, and places as a stage. Not a
 * document of its own (no `format`, no schema).
 *
 * - `kind`: `component` (a step, a tee or a handler, as it is placed) or `pipeline` (the class
 *   makes one: a nested pipeline).
 * - `title`: its short class name; `detail`: its full name.
 * - `file` and `line`: where its `__invoke()` is written, as a stage's (relative to the root
 *   given; with no root, the file's name only; outside the root and its packages, left out).
 * - `inputType`, `value` (the types it gives on the value track) and `errors` (the domain errors
 *   it gives), with short class names, as a stage's.
 * - `breaks`: whether a BrokenPipe can come out of it: a component not marked NoThrow; a pipeline
 *   whose declared errors name BrokenPipe.
 * - `effects`: a component marked #[Effects]: the effects it yields. `templates`: the template
 *   types its PHPDoc declares, which its types as written may use (bound when it is placed).
 * - `types`: what its type names stand for, as a document's `types` (full name, kind, file, line,
 *   summary, fields or cases), for the classes it takes, gives and yields.
 *
 * @phpstan-type Component array{
 *     kind: 'component'|'pipeline',
 *     title: string,
 *     detail: class-string,
 *     file?: string,
 *     line?: int,
 *     inputType: string,
 *     value: list<string>,
 *     errors: list<string>,
 *     breaks: bool,
 *     effects?: list<string>,
 *     templates?: list<string>,
 *     types?: array<string, array<string, mixed>>,
 * }
 */
final class ComponentExport
{
    private function __construct()
    {
    }

    /**
     * @param string|null $root the folder its file is given relative to (a project's); null: its name only
     * @return Component
     */
    public static function of(ComponentDescription $component, ?string $root = null): array
    {
        // '': no root (the file by its name only)
        $root = rtrim($root ?? '', '/');
        $file = $component->file === null ? null : Files::relative($component->file, $root);
        $exported = [
            'kind' => $component->kind,
            'title' => Types::short($component->class),
            'detail' => $component->class,
        ];
        if ($file !== null && $component->line !== null) {
            $exported['file'] = $file;
            $exported['line'] = $component->line;
        }
        $exported += [
            'inputType' => Types::types($component->inputType),
            'value' => array_map(Types::short(...), Types::valuesOf($component->outputType)),
            'errors' => array_map(Types::short(...), Types::errorsOf($component->outputType)),
            'breaks' => !$component->noThrow,
        ];
        if ($component->effects !== []) {
            $exported['effects'] = array_map(Types::short(...), $component->effects);
        }
        if ($component->templates !== []) {
            $exported['templates'] = $component->templates;
        }
        $types = TypeTable::ofComponent($component, static fn (string $file): ?string => Files::relative($file, $root));

        return $exported + ($types === [] ? [] : ['types' => $types]);
    }
}
