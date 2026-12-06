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
    public function __construct(private mixed $step, ?string $name = null)
    {
        $this->description = $step instanceof Pipeline
            ? new StepDescription('pipeline', $step->describe()->name, $step->describe()->input, 'mixed', [$step->describe()], false, $name)
            : new StepDescription('step', Callables::label($step), Callables::input($step), Callables::output($step), [], Callables::noThrow($step), $name);
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $step = $this->step;
        $call = $step instanceof Pipeline ? static fn (): mixed => $step->track($value, $observer) : static fn (): mixed => Failed::ifError($step($value));

        return Call::through($this->description, $value, $observer, $call, $this->description->noThrow ? null : fn (\Throwable $e): Failed => new Failed(new BrokenPipe($e, $this->description->label)));
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
