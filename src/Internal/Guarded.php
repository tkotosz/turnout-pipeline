<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Closure;
use Throwable;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Observer;
use Turnout\Pipeline\ObservesEffects;

/**
 * @internal An observer kept from changing the run: observing is never part of the flow. An
 * exception the observer throws is caught and reported as a warning, and the observer is told
 * nothing more of this run.
 */
final class Guarded implements ObservesEffects
{
    private bool $broken = false;

    private function __construct(private readonly Observer $observer)
    {
    }

    /** The observer, guarded (once: a run nested in a run keeps the guard it was given). */
    public static function around(?Observer $observer): ?Observer
    {
        return $observer === null || $observer instanceof self ? $observer : new self($observer);
    }

    public function started(StepDescription $step, mixed $input): void
    {
        $this->tell(fn () => $this->observer->started($step, $input));
    }

    public function gave(StepDescription $step, mixed $output): void
    {
        $this->tell(fn () => $this->observer->gave($step, $output));
    }

    public function failed(StepDescription $step, Throwable $exception): void
    {
        $this->tell(fn () => $this->observer->failed($step, $exception));
    }

    /** Told only to an observer that observes effects. */
    public function effect(StepDescription $step, Effect $effect, mixed $answer): void
    {
        if ($this->observer instanceof ObservesEffects) {
            $observer = $this->observer;
            $this->tell(static fn () => $observer->effect($step, $effect, $answer));
        }
    }

    /** @param Closure(): void $call */
    private function tell(Closure $call): void
    {
        if ($this->broken) {
            return;
        }
        try {
            $call();
        } catch (Throwable $exception) {
            $this->broken = true;
            $this->report($exception);
        }
    }

    private function report(Throwable $exception): void
    {
        $message = \sprintf(
            'The pipeline observer %s threw %s (%s); it is told nothing more of this run',
            get_debug_type($this->observer),
            get_debug_type($exception),
            $exception->getMessage(),
        );
        try {
            trigger_error($message, E_USER_WARNING);
        } catch (Throwable) {
            // an error handler turning warnings into exceptions (as frameworks do): the run still
            // goes on, and the message goes to PHP's error log
            error_log($message);
        }
    }
}
