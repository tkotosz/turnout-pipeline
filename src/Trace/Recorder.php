<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Trace;

use DateTimeImmutable;
use Throwable;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\Internal\ClassName;
use Turnout\Pipeline\Internal\StageIds;
use Turnout\Pipeline\ObservesEffects;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Progress;
use Turnout\Pipeline\Report;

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
 * Then each value is kept as data: an object by its public fields, or by what a `Describer`
 * makes of it (an HTTP request, keeping its data private). Whatever is named like a secret
 * (`SECRETS`, or the words given) is kept as `***`: a field, an array key, a header; and the
 * values a step gives and takes when the step, or the part of `all` it is in, is named so
 * (`HashPassword`, the part `password`).
 *
 * A step marked #[Effects] adds two events: `asked` for each question, with its `answer` (masked
 * as a secret when the question's class or the step is named like one), and `progress` for its
 * last Progress, written when the step ends and kept whether values are kept or not. Other
 * reports are not kept: they may hold anything (a log line).
 *
 * An exception (what a step threw, a BrokenPipe, an exception that left the run) is kept with
 * where it was thrown (`at`: its file and line), values or not; thrown in an installed package
 * (under `vendor/`), also with where the project's own code called into it (`from`). Given the
 * project's root, the files are relative to it, as a pipeline's export gives its steps'.
 *
 * @phpstan-import-type Thrown from Summary
 * @phpstan-type Summarised array{type: string, error?: true, broken?: true, at?: Thrown, text?: string, full?: mixed}
 * @phpstan-type Event array{
 *     stage: string,
 *     event: 'in'|'out'|'failed'|'asked'|'progress',
 *     value: Summarised,
 *     answer?: Summarised,
 *     progress?: array{done: int, total: int|null, label: string|null},
 *     ms: float,
 * }
 * @phpstan-type Trace array{
 *     format: string,
 *     id: string,
 *     pipeline: string,
 *     version: string,
 *     label: ?string,
 *     at: string,
 *     ms: float,
 *     outcome: 'value'|'error'|'thrown',
 *     failed: bool,
 *     input: Summarised,
 *     result: Summarised,
 *     events: list<Event>,
 * }
 */
final class Recorder implements ObservesEffects
{
    public const string FORMAT = 'turnout.trace/1';

    /** the words of names whose values are kept as `***`, unless others are given */
    public const array SECRETS = [
        'password',
        'passwd',
        'secret',
        'token',
        'authorization',
        'cookie',
        'apikey',
        'session',
        'credential',
    ];

    private readonly string $id;

    private readonly PipelineDescription $pipeline;

    private readonly string $version;

    /**
     * @var list<array{step: StepDescription, id: ?string, shown: bool, progress: ?array{Progress, float}}> the
     *     stages running now, the outermost first; a step's last Progress and when
     */
    private array $running = [];

    /** @var list<Event> */
    private array $events = [];

    private readonly float $started;

    private readonly Summary $summary;

    /**
     * @param Pipeline<never, mixed, DomainError> $pipeline any pipeline, whatever it takes
     * @param bool $values keep the values, not only their types
     * @param list<Describer> $describers asked about each object, before its public fields
     * @param list<string> $secrets words of names whose values are kept as `***`, any case, `-`
     *                              and `_` ignored (`apikey` masks `X-Api-Key`)
     * @param string|null $root the project's folder: where exceptions were thrown, given relative
     *                          to it (a place outside it left out); null: the files as PHP gives them
     */
    public function __construct(
        Pipeline $pipeline,
        bool $values = false,
        array $describers = [],
        array $secrets = self::SECRETS,
        ?string $root = null,
    ) {
        $this->id = new DateTimeImmutable()->format('Ymd-His-u') . '-' . bin2hex(random_bytes(2));
        $this->summary = new Summary($values, $describers, $secrets, $root);
        $this->pipeline = $pipeline->describe();
        $this->version = PipelineExport::of($this->pipeline)['version'];
        $this->started = hrtime(true) / 1e6;
    }

    /**
     * The run's id, made when the recorder is made (the time, then a few random characters:
     * `20261215-093000-123456-a1b2`), so it is known while the run goes; the document carries it.
     */
    public function id(): string
    {
        return $this->id;
    }

    public function started(StepDescription $step, mixed $input): void
    {
        $id = $this->idOf($step);
        // the pipeline wrapping a construct used as a step has no stage of its own
        $shown = StageIds::constructUsedAsStep($step) === null;
        $this->running[] = ['step' => $step, 'id' => $id, 'shown' => $shown, 'progress' => null];
        if ($shown) {
            $this->record($step, $id, 'in', $input);
        }
    }

    public function gave(StepDescription $step, mixed $output): void
    {
        $this->end('out', $output);
    }

    public function failed(StepDescription $step, Throwable $exception): void
    {
        $this->end('failed', $exception);
    }

    /** A question is kept with its answer; of the reports, only a step's last Progress (see end()). */
    public function effect(StepDescription $step, Effect $effect, mixed $answer): void
    {
        $at = array_key_last($this->running);
        if ($at === null || !$this->running[$at]['shown'] || $this->running[$at]['id'] === null) {
            return;
        }
        if ($effect instanceof Progress) {
            $this->running[$at]['progress'] = [$effect, $this->elapsed()];
        }
        // a Progress is a report too: kept only as the step's last one
        if ($effect instanceof Report) {
            return;
        }
        $id = $this->running[$at]['id'];
        $secret = $this->secret($step, $id) || $this->summary->isSecret(ClassName::short($effect::class));
        $this->events[] = [
            'stage' => $id,
            'event' => 'asked',
            'value' => $this->summary->of($effect, $secret),
            'answer' => $this->summary->of($answer, $secret),
            'ms' => $this->elapsed(),
        ];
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
    public function thrown(mixed $input, Throwable $exception, ?string $label = null): array
    {
        return $this->document($input, 'thrown', $exception, $label);
    }

    /**
     * @param 'value'|'error'|'thrown' $outcome
     * @return Trace
     */
    private function document(mixed $input, string $outcome, mixed $result, ?string $label): array
    {
        $now = new DateTimeImmutable();
        // something broke (a step threw), or the run did not end with a value; a domain error
        // handled on the way is the flow working (a route not taken, a 404 answered)
        $failed = $outcome !== 'value' || array_any(
            $this->events,
            static fn (array $e): bool => $e['event'] === 'failed' || ($e['value']['broken'] ?? false) === true,
        );

        return [
            'format' => self::FORMAT,
            'id' => $this->id,
            'pipeline' => $this->pipeline->name,
            'version' => $this->version,
            'label' => $label,
            'at' => $now->format(\DATE_ATOM),
            'ms' => $this->elapsed(),
            'outcome' => $outcome,
            'failed' => $failed,
            'input' => $this->summary->of($input),
            'result' => $this->summary->of($result),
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
        if ($ended !== null && $ended['shown'] && $ended['id'] !== null && $ended['progress'] !== null) {
            [$progress, $ms] = $ended['progress'];
            $this->events[] = [
                'stage' => $ended['id'],
                'event' => 'progress',
                'value' => $this->summary->of($progress),
                'progress' => ['done' => $progress->done, 'total' => $progress->total, 'label' => $progress->label],
                'ms' => $ms,
            ];
        }
        if ($ended !== null && $ended['shown']) {
            $this->record($ended['step'], $ended['id'], $event, $value);
        }
    }

    /** @param 'in'|'out'|'failed' $event */
    private function record(StepDescription $step, ?string $id, string $event, mixed $value): void
    {
        if ($id === null) {
            // a stage not in the pipeline described (not expected: every stage running is in it)
            return;
        }
        $this->events[] = [
            'stage' => $id,
            'event' => $event,
            'value' => $this->summary->of($value, $event !== 'failed' && $this->secret($step, $id)),
            'ms' => $this->elapsed(),
        ];
    }

    /**
     * Whether what a stage takes and gives is a secret as a whole: the step is named like one (its
     * name, its class), or a part of `all` it is in is (its id holds the part's name).
     */
    private function secret(StepDescription $step, string $id): bool
    {
        $names = [...explode('.', $id), $step->name ?? '', $step->file === null ? '' : ClassName::short($step->label)];

        return array_any($names, $this->summary->isSecret(...));
    }

    /** The time since the run started, in milliseconds. */
    private function elapsed(): float
    {
        return round(hrtime(true) / 1e6 - $this->started, 3);
    }
}
