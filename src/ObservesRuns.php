<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/**
 * An observer also told when a run as a whole starts and ends: a span or a log line for the
 * run, holding its stages'.
 *
 * The library never calls it: `run()` runs a pipeline, and knows nothing of a run's name, of
 * whether it is recorded or of how it ends for the application. Whatever runs pipelines (a
 * framework, an application) tells the observers it gives `run()` that implement it, around the
 * run: `runStarted()` before, `runEnded()` after, once each.
 */
interface ObservesRuns extends Observer
{
    /**
     * Before the run.
     *
     * @param string $name the run's name, as the runner gives it (the pipeline's, a route's)
     * @param string|null $runId the run's id when it is recorded (`Trace\Recorder::id()`), null
     *                           otherwise
     */
    public function runStarted(string $name, ?string $runId): void;

    /**
     * After the run.
     *
     * @param 'value'|'error'|'broken'|'thrown' $outcome how it ended: `value`, a value; `error`, a
     *                                                   domain error; `broken`, a BrokenPipe (a
     *                                                   stage threw, and the pipeline gave it on
     *                                                   as its error); `thrown`, an exception that
     *                                                   left the run
     * @param bool $kept whether its trace was kept (a run to replay)
     */
    public function runEnded(string $outcome, bool $kept): void;
}
