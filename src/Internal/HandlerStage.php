<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Tkotosz\Types\Type;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Observer;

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

    private bool $marked;

    /**
     * A callable taking the errors its parameter names (every error when it names none), or a
     * pipeline taking the errors its input matches: it gets the error as the input on its value
     * track, and what it ends with is sorted like a callable's result (ending with the error it
     * took keeps it an error).
     *
     * @param (callable(DomainError): mixed)|Stages $handler a callable, or a handler pipeline's stages
     * @param class-string|null $madeBy the class that made the handler pipeline, if one did
     */
    public function __construct(private mixed $handler, private ?string $name = null, ?string $madeBy = null)
    {
        $this->marked = !$handler instanceof Stages && Callables::marked($handler);
        if ($handler instanceof Stages) {
            $pipeline = $handler->describe();
            $this->description = new StepDescription(
                'handler',
                $madeBy ?? $pipeline->name,
                $pipeline->inputType,
                'mixed',
                [$pipeline],
                false,
                $name,
                ...Callables::madeAt($madeBy),
            );
            $this->takes = $handler->inputType;
        } else {
            $this->description = new StepDescription(
                'handler',
                Callables::label($handler),
                Callables::input($handler),
                Callables::output($handler),
                [],
                Callables::noThrow($handler),
                $name ?? Callables::name($handler),
                ...Callables::location($handler),
                templates: Callables::templates($handler),
                effects: Callables::effects($handler),
            );
            $this->takes = Callables::takes($handler);
        }
    }

    public function run(mixed $value, ?Observer $observer, ?Answers $answers): mixed
    {
        if (!$value instanceof Failed || !$this->takes($value->error)) {
            return $value;
        }
        $error = $value->error;
        $handler = $this->handler;
        // what it gives is sorted by type, a pipeline's too: giving back the error it took keeps it an error
        $description = $this->description;
        $call = match (true) {
            $handler instanceof Stages => static fn (): mixed => Failed::ifError(
                $handler->run($error, $observer, $answers),
            ),
            $this->marked => static fn (): mixed => Failed::ifError(
                Driven::run($handler($error), $description, $observer, $answers),
            ),
            default => static fn (): mixed => Failed::ifError($handler($error)),
        };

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

    public function resolve(Resolving $resolving): Stage
    {
        return $this->handler instanceof Stages && $this->handler->unresolved() !== []
            ? new self($this->handler->resolve($resolving), $this->name)
            : $this;
    }

    public function unresolved(): array
    {
        return $this->handler instanceof Stages ? $this->handler->unresolved() : [];
    }
}
