<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\BrokenPipe;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;

/**
 * @internal A dead-end action on the value track: the value goes on unchanged, unless the action
 * returns a domain error (which goes on instead) or throws (a BrokenPipe).
 */
final readonly class TeeStage implements Stage
{
    private StepDescription $description;

    /** @param callable(mixed): mixed $action */
    public function __construct(private mixed $action, ?string $name = null)
    {
        $this->description = new StepDescription('tee', Callables::label($action), Callables::input($action), Callables::output($action), [], Callables::noThrow($action), $name);
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $action = $this->action;
        $result = Call::through($this->description, $value, $observer, static fn (): mixed => Failed::ifError($action($value)), $this->description->noThrow ? null : fn (\Throwable $e): Failed => new Failed(new BrokenPipe($e, $this->description->label)));

        return $result instanceof Failed ? $result : $value;
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
