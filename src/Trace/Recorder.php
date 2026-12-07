<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Trace;

use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Observer;
use Turnout\Pipeline\Viewer\Export;
use Turnout\Pipeline\Pipeline;

/**
 * Records one run of a pipeline: every event (a stage started, gave, failed), tied to the stage's
 * id in the pipeline's export (the ids the viewer's boards use), with a summary of the value and
 * the time since the run started. Give it to `$pipeline->run($input, $recorder)`.
 *
 * @phpstan-type Event array{stage: string, event: 'in'|'out'|'failed', value: array{type: string, error?: true, broken?: true, text?: string}, ms: float}
 */
final class Recorder implements Observer
{
    /** @var array<string, string> */
    private readonly array $keys;

    /** @var list<int> the descriptions of the stages running now, from the root */
    private array $running = [];

    /** @var list<Event> */
    private array $events = [];

    private readonly float $started;

    /** @param Pipeline<mixed, mixed, DomainError> $pipeline */
    public function __construct(Pipeline $pipeline, private readonly bool $values = false)
    {
        $this->keys = Export::keys($pipeline->describe());
        $this->started = hrtime(true) / 1e6;
    }

    public function started(StepDescription $step, mixed $input): void
    {
        $this->running[] = spl_object_id($step);
        $this->record('in', $input);
    }

    public function gave(StepDescription $step, mixed $output): void
    {
        $this->record('out', $output);
        array_pop($this->running);
    }

    public function failed(StepDescription $step, \Throwable $exception): void
    {
        $this->record('failed', $exception);
        array_pop($this->running);
    }

    /** @return list<Event> */
    public function events(): array
    {
        return $this->events;
    }

    /** The time since the run started, in milliseconds. */
    public function elapsed(): float
    {
        return round(hrtime(true) / 1e6 - $this->started, 3);
    }

    /** @param 'in'|'out'|'failed' $event */
    private function record(string $event, mixed $value): void
    {
        $stage = $this->keys[implode('/', $this->running)] ?? null;
        if ($stage === null) {
            // a stage the export does not show: the wrapper of a construct used as a step
            return;
        }
        $this->events[] = ['stage' => $stage, 'event' => $event, 'value' => Summary::of($value, $this->values), 'ms' => $this->elapsed()];
    }
}
