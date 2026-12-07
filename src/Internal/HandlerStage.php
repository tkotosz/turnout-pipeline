<?php

declare(strict_types=1);

namespace Turnout\Internal;

use Turnout\BrokenPipe;
use Turnout\Description\StepDescription;
use Turnout\DomainError;
use Turnout\Observer;
use Turnout\Pipeline;
use Turnout\Types\Type;

/**
 * @internal A handler on the error track: it takes the errors its parameter names; a value and
 * the other errors pass by. What it returns goes on: a value back on the value track, an error
 * on the error track. An exception it throws becomes a BrokenPipe, for the handlers after it,
 * unless it is marked NoThrow.
 */
final readonly class HandlerStage implements Stage
{
    private StepDescription $description;

    /** @var Type<mixed> the errors it takes */
    private Type $takes;

    /**
     * A callable taking the errors its parameter names (every error when it names none), or a
     * pipeline taking the errors its input matches: it gets the error as the input on its value
     * track.
     *
     * @param callable(DomainError): mixed $handler
     */
    public function __construct(private mixed $handler, ?string $name = null)
    {
        if ($handler instanceof Pipeline) {
            $pipeline = $handler->describe();
            $this->description = new StepDescription('handler', $pipeline->name, $pipeline->input, 'mixed', [$pipeline], false, $name);
            $this->takes = $handler->input();
        } else {
            $this->description = new StepDescription('handler', Callables::label($handler), Callables::input($handler), Callables::output($handler), [], Callables::noThrow($handler), $name);
            $classes = Callables::accepts($handler);
            $this->takes = $classes === [] ? Type::of(DomainError::class) : Type::anyOf(...$classes);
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

        // its exception becomes a BrokenPipe for the handlers after it (unless it is marked NoThrow)
        return Call::through($this->description, $error, $observer, $call);
    }

    private function takes(DomainError $error): bool
    {
        return $this->takes->matches($error);
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
