<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Trace;

use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\Internal\StageIds;
use Turnout\Pipeline\Observer;
use Turnout\Pipeline\Pipeline;

/**
 * Records one run of a pipeline, and gives it as plain data for JSON (the format
 * `turnout.trace/1`): every event (a stage started, gave, failed), named by the stage's id in the
 * pipeline's export, with a summary of the value and the time since the run started. Keeping the
 * trace (where, how many) is the application's choice:
 *
 *     $recorder = new Recorder($pipeline);
 *     try {
 *         $result = $pipeline->run($input, $recorder);
 *         $trace = $recorder->trace($input, $result, 'POST /users');
 *     } catch (\Throwable $exception) {
 *         $trace = $recorder->thrown($input, $exception, 'POST /users');
 *         throw $exception;
 *     }
 *
 * Values may be personal data: only their types are kept, unless asked for (`values: true`).
 *
 * @phpstan-type Summarised array{type: string, error?: true, broken?: true, text?: string, full?: mixed}
 * @phpstan-type Event array{stage: string, event: 'in'|'out'|'failed', value: Summarised, ms: float}
 * @phpstan-type Trace array{format: string, id: string, pipeline: string, version: string, label: ?string, at: string, ms: float, outcome: 'value'|'error'|'thrown', failed: bool, input: Summarised, result: Summarised, events: list<Event>}
 */
final class Recorder implements Observer
{
    public const string FORMAT = 'turnout.trace/1';

    private readonly PipelineDescription $pipeline;

    private readonly string $version;

    /** @var list<array{step: StepDescription, id: ?string, shown: bool}> the stages running now, the outermost first */
    private array $running = [];

    /** @var list<Event> */
    private array $events = [];

    private readonly float $started;

    /** @param Pipeline<mixed, mixed, DomainError> $pipeline */
    public function __construct(Pipeline $pipeline, private readonly bool $values = false)
    {
        $this->pipeline = $pipeline->describe();
        $this->version = PipelineExport::of($this->pipeline)['version'];
        $this->started = hrtime(true) / 1e6;
    }

    public function started(StepDescription $step, mixed $input): void
    {
        $id = $this->idOf($step);
        // the pipeline wrapping a construct used as a step has no stage of its own
        $shown = StageIds::constructUsedAsStep($step) === null;
        $this->running[] = ['step' => $step, 'id' => $id, 'shown' => $shown];
        if ($shown) {
            $this->record($id, 'in', $input);
        }
    }

    public function gave(StepDescription $step, mixed $output): void
    {
        $this->end('out', $output);
    }

    public function failed(StepDescription $step, \Throwable $exception): void
    {
        $this->end('failed', $exception);
    }

    /**
     * The run, once it has ended with a value or a domain error.
     *
     * @param string|null $label what people read for the run (`POST /users`): the application
     *                           chooses what it may show
     * @return Trace
     */
    public function trace(mixed $input, mixed $result, ?string $label = null): array
    {
        return $this->document($input, $result instanceof DomainError ? 'error' : 'value', $result, $label);
    }

    /**
     * The run, once an exception has left it (code that declared it throws nothing, and threw).
     *
     * @return Trace
     */
    public function thrown(mixed $input, \Throwable $exception, ?string $label = null): array
    {
        return $this->document($input, 'thrown', $exception, $label);
    }

    /**
     * @param 'value'|'error'|'thrown' $outcome
     * @return Trace
     */
    private function document(mixed $input, string $outcome, mixed $result, ?string $label): array
    {
        $now = new \DateTimeImmutable();
        // something broke (a step threw), or the run did not end with a value; a domain error
        // handled on the way is the flow working (a route not taken, a 404 answered)
        $failed = $outcome !== 'value' || array_any($this->events, static fn (array $e): bool => $e['event'] === 'failed' || ($e['value']['broken'] ?? false) === true);

        return [
            'format' => self::FORMAT,
            'id' => $now->format('Ymd-His-u') . '-' . bin2hex(random_bytes(2)),
            'pipeline' => $this->pipeline->name,
            'version' => $this->version,
            'label' => $label,
            'at' => $now->format(\DATE_ATOM),
            'ms' => $this->elapsed(),
            'outcome' => $outcome,
            'failed' => $failed,
            'input' => Summary::of($input, $this->values),
            'result' => Summary::of($result, $this->values),
            'events' => $this->events,
        ];
    }

    /**
     * The id of a stage starting: its position in the pipeline (the stage running it holds it), as
     * the export gives it. The construct a step only wraps takes the step's id.
     */
    private function idOf(StepDescription $step): ?string
    {
        $holder = $this->running === [] ? null : $this->running[array_key_last($this->running)];
        if ($holder === null) {
            $index = array_search($step, $this->pipeline->steps, true);

            return is_int($index) ? StageIds::top($index) : null;
        }
        if ($holder['id'] === null) {
            return null;
        }
        foreach ($holder['step']->holds as $key => $held) {
            $index = array_search($step, $held->steps, true);
            if (is_int($index)) {
                return $holder['shown'] ? StageIds::inside(StageIds::held($holder['id'], $key), $index) : $holder['id'];
            }
        }

        return null;
    }

    /** @param 'out'|'failed' $event */
    private function end(string $event, mixed $value): void
    {
        $ended = array_pop($this->running);
        if ($ended !== null && $ended['shown']) {
            $this->record($ended['id'], $event, $value);
        }
    }

    /** @param 'in'|'out'|'failed' $event */
    private function record(?string $id, string $event, mixed $value): void
    {
        if ($id === null) {
            // a stage not in the pipeline described (not expected: every stage running is in it)
            return;
        }
        $this->events[] = ['stage' => $id, 'event' => $event, 'value' => Summary::of($value, $this->values), 'ms' => $this->elapsed()];
    }

    /** The time since the run started, in milliseconds. */
    private function elapsed(): float
    {
        return round(hrtime(true) / 1e6 - $this->started, 3);
    }
}
