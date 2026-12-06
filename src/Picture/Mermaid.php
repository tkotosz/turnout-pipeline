<?php

declare(strict_types=1);

namespace Pipeline\Picture;

use Pipeline\BrokenPipe;
use Pipeline\Description\PipelineDescription;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Invalid;
use Pipeline\NoneAccepted;
use Pipeline\NotAccepted;

/**
 * A pipeline as a Mermaid flowchart, from its description: steps on the value track (solid
 * arrows), the domain errors each step can give on the error track (dashed arrows, named after
 * the error), each going to the first handler after it that takes it, or out of the pipeline
 * when none does. Nested pipelines and constructs are boxes holding their pipelines. Exceptions
 * (BrokenPipe) can come from any step: a handler taking them is drawn fed by "any step throws".
 *
 * The picture follows the types written on steps and handlers; a step without a return type is
 * drawn without errors.
 */
final class Mermaid
{
    /** marks a node whose input a choose's pipeline did not take: it goes on to the next one */
    private const string DECLINED = '~';

    /** @var list<string> the nodes and boxes */
    private array $lines = [];

    /**
     * @var list<string> the arrows and styles, written after every box: Mermaid puts a node in
     *      the first box where an arrow mentions it
     */
    private array $arrows = [];

    private int $next = 0;

    private ?string $throws = null;

    /** the box being drawn */
    private string $current = '';

    private function __construct()
    {
    }

    public static function of(PipelineDescription $pipeline): string
    {
        $picture = new self();
        $in = $picture->node('([' . self::text('▶ ' . Types::short($pipeline->input)) . '])');
        $drawn = $picture->pipeline($pipeline, [$in]);
        $out = $picture->node('([' . self::text('✔ ' . $pipeline->name) . '])');
        foreach ($drawn['values'] as $from) {
            $picture->arrows[] = "    $from --> $out";
        }
        if ($drawn['errors'] !== []) {
            $left = $picture->node('([' . self::text('✖ errors out') . '])');
            foreach ($drawn['errors'] as [$from, $error]) {
                $picture->arrows[] = "    $from -. " . self::text(Types::short($error)) . " .-> $left";
            }
            $picture->arrows[] = "    style $left stroke:#c0392b,color:#c0392b";
        }

        return "flowchart TD\n" . implode("\n", [...$picture->lines, ...$picture->arrows]) . "\n";
    }

    /**
     * Draws a pipeline's stages in order, the values of `$from` flowing into its first one.
     *
     * @param list<string> $from the nodes whose value goes in
     * @return array{values: list<string>, errors: list<array{string, string}>} the nodes whose
     *         value comes out, and the errors still open (the node giving it, the error's class)
     */
    private function pipeline(PipelineDescription $pipeline, array $from): array
    {
        $current = $from;
        /** @var list<array{string, string}> $open */
        $open = [];
        foreach ($pipeline->steps as $step) {
            if ($step->kind === 'handler') {
                // a pipeline as a handler gives what its pipeline gives
                $output = isset($step->holds[0]) ? implode('|', Export::of($step->holds[0])['value']) : Types::types($step->output);
                $handler = $this->node('{{' . self::text(self::named($step->name ?? $step->label, Types::types($step->input) . ' → ' . $output)) . '}}');
                $this->arrows[] = "    style $handler stroke:#c0392b";
                $taken = Types::classes($step->input);
                $still = [];
                foreach ($open as [$source, $error]) {
                    if (Types::takes($taken, $error)) {
                        $this->arrows[] = "    $source -. " . self::text(Types::short($error)) . " .-> $handler";
                    } else {
                        $still[] = [$source, $error];
                    }
                }
                if (Types::takes($taken, BrokenPipe::class) && in_array(BrokenPipe::class, $taken, true)) {
                    $this->arrows[] = '    ' . $this->throws() . " -. BrokenPipe .-> $handler";
                }
                $open = $still;
                foreach (Types::errorsOf($step->output) as $error) {
                    $open[] = [$handler, $error];
                }
                if (Types::valuesOf($step->output) !== []) {
                    $current[] = $handler;
                }
                continue;
            }
            $drawn = $this->stage($step, $current);
            $current = $drawn['values'];
            $open = [...$open, ...$drawn['errors']];
        }

        return ['values' => $current, 'errors' => $open];
    }

    /**
     * A stage on the value track: a step, a tee, a nested pipeline or a construct.
     *
     * @param list<string> $from
     * @return array{values: list<string>, errors: list<array{string, string}>, box?: string}
     */
    private function stage(StepDescription $step, array $from): array
    {
        switch ($step->kind) {
            case 'step':
            case 'tee':
                $shape = $step->kind === 'tee' ? ['[/', '/]'] : ['[', ']'];
                $node = $this->node($shape[0] . self::text(($step->kind === 'tee' ? 'tee ' : '') . self::named($step->name ?? $step->label, Types::types($step->input) . ' → ' . Types::types($step->output))) . $shape[1]);
                $this->edges($from, $node);

                return ['values' => [$node], 'errors' => self::from($node, Types::errorsOf($step->output))];
            case 'pipeline':
                $nested = $step->holds[0] ?? throw new \LogicException('no pipeline');
                $only = count($nested->steps) === 1 ? $nested->steps[0] : null;
                if ($only !== null && in_array($only->kind, ['choose', 'all', 'validateAll', 'each', 'validateEach'], true)) {
                    // a construct used as a step: drawn as the construct, not inside a box of its own
                    return $this->stage($only, $from);
                }

                return $this->box($step->label, fn (): array => $this->pipeline($nested, $from));
            case 'each':
            case 'validateEach':
                $box = $step->kind === 'each' ? 'each item' : 'validate each item';
                $drawn = $this->box($box, fn (): array => $this->pipeline($step->holds[0] ?? throw new \LogicException('no pipeline'), $from));

                return $step->kind === 'each' ? $drawn : ['values' => $drawn['values'], 'errors' => self::collected($drawn['errors'], $drawn['box'])];
            case 'choose':
                return $this->box('choose', function () use ($step, $from): array {
                    $values = [];
                    $errors = [];
                    $declined = $from;
                    foreach ($step->holds as $choice) {
                        $drawn = $this->box($choice->name, fn (): array => $this->pipeline($choice, $declined), 'try');
                        $values = [...$values, ...$drawn['values']];
                        $declined = [];
                        foreach ($drawn['errors'] as [$source, $error]) {
                            if (is_a($error, NotAccepted::class, true)) {
                                $declined[] = self::DECLINED . $source;
                            } else {
                                $errors[] = [$source, $error];
                            }
                        }
                    }
                    foreach ($declined as $source) {
                        $errors[] = [substr($source, strlen(self::DECLINED)), NoneAccepted::class];
                    }

                    return ['values' => $values, 'errors' => $errors];
                });
            case 'all':
            case 'validateAll':
                return $this->box($step->kind === 'all' ? 'all' : 'validate all', function () use ($step, $from): array {
                    $values = [];
                    $errors = [];
                    foreach ($step->holds as $part) {
                        $drawn = $this->box($part->name, fn (): array => $this->pipeline($part, $from));
                        $values = [...$values, ...$drawn['values']];
                        $errors = [...$errors, ...$drawn['errors']];
                    }
                    $combine = $this->node('[' . self::text(match (true) {
                        $step->name !== null => $step->name . "\n→ " . Types::types($step->output),
                        Types::isClosure($step->label) => 'into ' . Types::types($step->output),
                        default => 'into ' . Types::short($step->label) . "\n→ " . Types::types($step->output),
                    }) . ']');
                    $this->edges($values, $combine);
                    $errors = $step->kind === 'all' ? $errors : self::collected($errors, $this->current);

                    return ['values' => [$combine], 'errors' => [...$errors, ...self::from($combine, Types::errorsOf($step->output))]];
                });
            default:
                throw new \LogicException("Unknown stage $step->kind");
        }
    }

    /**
     * A box (a Mermaid subgraph) around what `$draw` draws.
     *
     * @param \Closure(): array{values: list<string>, errors: list<array{string, string}>} $draw
     * @return array{values: list<string>, errors: list<array{string, string}>, box: string}
     */
    private function box(string $title, \Closure $draw, string $note = ''): array
    {
        $id = 'b' . $this->next++;
        $this->lines[] = '    subgraph ' . $id . '[' . self::text(($note === '' ? '' : $note . ': ') . $title) . ']';
        [$outer, $this->current] = [$this->current, $id];
        $drawn = $draw();
        $this->current = $outer;
        $this->lines[] = '    end';

        return [...$drawn, 'box' => $id];
    }

    /**
     * The errors of a validation box: the domain errors inside it come out of the box as one
     * Invalid; a BrokenPipe comes out as it is, from where it was given.
     *
     * @param list<array{string, string}> $inside
     * @return list<array{string, string}>
     */
    private static function collected(array $inside, string $box): array
    {
        $errors = [];
        foreach ($inside as [$source, $error]) {
            $errors[] = is_a($error, BrokenPipe::class, true) ? [$source, $error] : [$box, Invalid::class];
        }
        $unique = [];
        foreach ($errors as [$source, $error]) {
            $unique[$source . ' ' . $error] = [$source, $error];
        }

        return array_values($unique);
    }

    /**
     * Arrows from each node of `$from` to `$to`: a value, or (a node marked DECLINED) the input a
     * pipeline of a choose did not take, going on to the next one.
     *
     * @param list<string> $from
     */
    private function edges(array $from, string $to): void
    {
        foreach ($from as $source) {
            $this->arrows[] = str_starts_with($source, self::DECLINED)
                ? '    ' . substr($source, strlen(self::DECLINED)) . ' -. "not accepted" .-> ' . $to
                : "    $source --> $to";
        }
    }

    private function node(string $shape): string
    {
        $id = 'n' . $this->next++;
        $this->lines[] = '    ' . $id . $shape;

        return $id;
    }

    private function throws(): string
    {
        if ($this->throws === null) {
            $this->throws = $this->node('>' . self::text('⚡ any step throws') . ']');
            $this->arrows[] = '    style ' . $this->throws . ' stroke:#c0392b,stroke-dasharray:4';
        }

        return $this->throws;
    }

    /**
     * @param list<string> $errors
     * @return list<array{string, string}>
     */
    private static function from(string $node, array $errors): array
    {
        return array_map(static fn (string $error): array => [$node, $error], $errors);
    }

    /**
     * A node's text: a named step's name above its types; a closure's types alone (where it is
     * written, its file and line, says nothing about what it does).
     */
    private static function named(string $label, string $types): string
    {
        return Types::isClosure($label) ? $types : Types::short($label) . "\n" . $types;
    }

    /** Text for a Mermaid label: quoted, with line breaks and the characters Mermaid reads otherwise escaped. */
    private static function text(string $text): string
    {
        return '"' . str_replace(['"', '<', '>', "\n"], ['#quot;', '#lt;', '#gt;', '<br/>'], $text) . '"';
    }
}
