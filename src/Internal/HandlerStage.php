<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\BrokenPipe;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/**
 * @internal A handler on the error track: it takes the errors its parameter names; a value and
 * the other errors pass by. What it returns goes on: a value back on the value track, an error
 * on the error track. An exception it throws becomes a BrokenPipe, for the handlers after it,
 * unless it is marked NoThrow.
 */
final readonly class HandlerStage implements Stage
{
    private StepDescription $description;

    /** @var list<string> */
    private array $accepts;

    /**
     * A callable taking the errors its parameter names, or a pipeline taking the errors of the
     * class it starts from: it gets the error as the input on its value track.
     *
     * @param callable(DomainError): mixed $handler
     */
    public function __construct(private mixed $handler, ?string $name = null)
    {
        if ($handler instanceof Pipeline) {
            $pipeline = $handler->describe();
            $this->description = new StepDescription('handler', $pipeline->name, $pipeline->input, 'mixed', [$pipeline], false, $name);
            $this->accepts = [$pipeline->input];
        } else {
            $this->description = new StepDescription('handler', Callables::label($handler), Callables::input($handler), Callables::output($handler), [], Callables::noThrow($handler), $name);
            $this->accepts = Callables::accepts($handler);
        }
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if (!$value instanceof Failed || !$this->takes($value->error)) {
            return $value;
        }
        $error = $value->error;
        $handler = $this->handler;
        $call = $handler instanceof Pipeline
            ? static fn (): mixed => $handler->track($error, $observer)
            : static fn (): mixed => Failed::ifError($handler($error));

        // its exception becomes a BrokenPipe, going on to the handlers after it, unless it is marked
        // NoThrow (then the claim was wrong: it leaves the run)
        return Call::through($this->description, $error, $observer, $call, $this->description->noThrow ? null : fn (\Throwable $e): Failed => new Failed(new BrokenPipe($e, $this->description->label)));
    }

    private function takes(DomainError $error): bool
    {
        if ($this->accepts === []) {
            return true;
        }
        foreach ($this->accepts as $class) {
            if ($error instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
