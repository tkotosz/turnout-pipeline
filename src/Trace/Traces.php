<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Trace;

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

/**
 * Runs pipelines recording each run, and keeps the traces as JSON files in a folder, one folder
 * per pipeline: every run, or only failures; at most a number of files per pipeline, the oldest
 * removed first. The viewer replays them (`turnout view --traces <folder>`).
 *
 * @phpstan-import-type Event from Recorder
 * @phpstan-type Trace array{id: string, pipeline: string, label: ?string, at: string, ms: float, outcome: 'value'|'error'|'thrown', failed: bool, input: array<string, mixed>, result: array<string, mixed>, events: list<Event>}
 * @phpstan-type Run array{id: string, label: ?string, at: string, ms: float, outcome: 'value'|'error'|'thrown', failed: bool, result: array<string, mixed>}
 */
final readonly class Traces
{
    public function __construct(
        private string $folder,
        private Keep $keep = Keep::Failures,
        private bool $values = false,
        private int $most = 200,
    ) {
    }

    /**
     * Runs the pipeline on the input, as `$pipeline($input)` does, and keeps the trace. An
     * exception leaving the run is recorded, then thrown on. The label tells the run apart in the
     * viewer's list (`GET /users/ada`): the application chooses what it may show.
     *
     * @template TIn
     * @template TOut
     * @template TErr of DomainError
     * @param Pipeline<TIn, TOut, TErr> $pipeline
     * @param TIn $input
     * @return TOut|TErr
     */
    public function run(string $name, Pipeline $pipeline, mixed $input, ?string $label = null): mixed
    {
        $recorder = new Recorder($pipeline, $this->values);
        try {
            $result = $pipeline->run($input, $recorder);
        } catch (\Throwable $exception) {
            $this->keep($name, $label, $recorder, $input, 'thrown', $exception);
            throw $exception;
        }
        $this->keep($name, $label, $recorder, $input, $result instanceof DomainError ? 'error' : 'value', $result);

        return $result;
    }

    /**
     * The runs kept of a pipeline, newest first.
     *
     * @return list<Run>
     */
    public function runs(string $name): array
    {
        $files = glob($this->folderOf($name) . '/*.json') ?: [];
        rsort($files);
        $runs = [];
        foreach ($files as $file) {
            $trace = self::read($file);
            if ($trace !== null) {
                $runs[] = ['id' => $trace['id'], 'label' => $trace['label'] ?? null, 'at' => $trace['at'], 'ms' => $trace['ms'], 'outcome' => $trace['outcome'], 'failed' => $trace['failed'], 'result' => $trace['result']];
            }
        }

        return $runs;
    }

    /**
     * One run kept, by its id; null when there is none (or the id is not one).
     *
     * @return Trace|null
     */
    public function trace(string $name, string $id): ?array
    {
        if (preg_match('/^[0-9a-z-]+$/', $id) !== 1) {
            return null;
        }

        return self::read($this->folderOf($name) . "/$id.json");
    }

    /** @param 'value'|'error'|'thrown' $outcome */
    private function keep(string $name, ?string $label, Recorder $recorder, mixed $input, string $outcome, mixed $result): void
    {
        $events = $recorder->events();
        // something broke (a step threw), or the run did not end with a value; a domain error handled
        // on the way is the flow working (a route not taken, a 404 answered)
        $failed = $outcome !== 'value' || array_any($events, static fn (array $e): bool => $e['event'] === 'failed' || ($e['value']['broken'] ?? false) === true);
        if ($this->keep === Keep::Failures && !$failed) {
            return;
        }
        $folder = $this->folderOf($name);
        if (!is_dir($folder) && !mkdir($folder, 0o777, true) && !is_dir($folder)) {
            return;
        }
        $now = new \DateTimeImmutable();
        $id = $now->format('Ymd-His-u') . '-' . bin2hex(random_bytes(2));
        $trace = [
            'id' => $id,
            'pipeline' => $name,
            'label' => $label,
            'at' => $now->format(\DATE_ATOM),
            'ms' => $recorder->elapsed(),
            'outcome' => $outcome,
            'failed' => $failed,
            'input' => Summary::of($input, $this->values),
            'result' => Summary::of($result, $this->values),
            'events' => $events,
        ];
        file_put_contents("$folder/$id.json", json_encode($trace, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->prune($folder);
    }

    private function prune(string $folder): void
    {
        $files = glob("$folder/*.json") ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - $this->most)) as $old) {
            @unlink($old);
        }
    }

    private function folderOf(string $name): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

        return rtrim($this->folder, '/') . '/' . ($slug === '' ? 'pipeline' : $slug);
    }

    /** @return Trace|null */
    private static function read(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $trace = json_decode((string) file_get_contents($file), true);

        /** @var Trace|null */
        return is_array($trace) && is_string($trace['id'] ?? null) ? $trace : null;
    }
}
