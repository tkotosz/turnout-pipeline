<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\BrokenPipe;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/** @internal A step on the value track: an error passes by; an exception becomes a BrokenPipe. */
final readonly class StepStage implements Stage
{
    private StepDescription $description;

    /** @param callable(mixed): mixed $step */
    public function __construct(private mixed $step)
    {
        $this->description = $step instanceof Pipeline
            ? new StepDescription('pipeline', $step->describe()->name, $step->describe()->input, 'mixed', [$step->describe()])
            : new StepDescription('step', Callables::label($step), Callables::input($step), Callables::output($step));
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof DomainError) {
            return $value;
        }
        $step = $this->step;
        $call = $step instanceof Pipeline ? static fn (): mixed => $step->run($value, $observer) : static fn (): mixed => $step($value);

        return Call::through($this->description, $value, $observer, $call, fn (\Throwable $e): BrokenPipe => new BrokenPipe($e, $this->description->label));
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
