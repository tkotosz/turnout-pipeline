<?php

declare(strict_types=1);

namespace Turnout;

use Turnout\Description\PipelineDescription;
use Turnout\Internal\ClassName;
use Turnout\Internal\Escaping;
use Turnout\Internal\Failed;
use Turnout\Internal\Guarded;
use Turnout\Internal\HandlerStage;
use Turnout\Internal\Stage;
use Turnout\Internal\StepStage;
use Turnout\Internal\TeeStage;
use Turnout\Types\Type;

/**
 * A pipeline: steps on the value track, handlers on the error track, run in order. PHPStan knows
 * what it takes (TIn), the value it gives (TOut) and every domain error it can end with (TErr),
 * growing as steps are added and shrinking as handlers recover (see the PHPStan extension that
 * comes with it).
 *
 * @template-contravariant TIn
 * @template-covariant TOut
 * @template-covariant TErr of DomainError
 */
final readonly class Pipeline
{
    /**
     * @param Type<mixed> $inputType
     * @param list<Stage> $stages
     */
    private function __construct(
        private string $name,
        private Type $inputType,
        private array $stages,
    ) {
    }

    /**
     * Starts a pipeline taking a value of this type: a class (`User::class`), or any type as a
     * `Type` (`Type::string()`, `Type::listOf(User::class)`, `Type::anyOf(Taken::class, Down::class)`).
     *
     * @template T
     * @param class-string<T>|Type<T> $type
     * @param string|null $name what people read; the type with short class names when not given
     * @return Pipeline<T, T, never>
     * @throws \InvalidArgumentException when a class string names no class
     */
    public static function for(string|Type $type, ?string $name = null): self
    {
        /** @var Type<mixed> $type a class string is the type of its objects */
        $type = is_string($type) ? Type::of($type) : $type;

        /** @var Pipeline<T, T, never> */
        return new self($name ?? ClassName::shortIn($type->toString()), $type, []);
    }

    /**
     * Adds a step on the value track. Its return type is split into the next value and the domain
     * errors it can give; a step that throws gives a BrokenPipe, unless it declares it throws
     * nothing (`#[NoThrow]`, `@throws void`).
     *
     * @template TStep
     * @param callable(TOut): TStep $step a callable, or another pipeline
     * @param string|null $name what people read for it (in the viewer), instead of its class or its types
     * @return Pipeline<TIn, (TStep is DomainError ? never : TStep), TErr|(TStep is DomainError ? TStep : never)|DeclaredThrows<'step', BrokenPipe>>
     */
    public function pipe(callable $step, ?string $name = null): self
    {
        /** @var callable(mixed): mixed $step */
        $stage = new StepStage($step, $name);

        /** @var Pipeline<TIn, (TStep is DomainError ? never : TStep), TErr|(TStep is DomainError ? TStep : never)|DeclaredThrows<'step', BrokenPipe>> */
        return new self($this->name, $this->inputType, [...$this->stages, $stage]);
    }

    /**
     * Adds a dead-end action: it gets the value and the value goes on unchanged (sending a mail,
     * writing a log). A domain error it returns goes on the error track; an exception becomes a
     * BrokenPipe, unless it declares it throws nothing.
     *
     * @template TResult
     * @param callable(TOut): TResult $action
     * @param string|null $name what people read for it (in the viewer), instead of its class or its types
     * @return Pipeline<TIn, TOut, TErr|(TResult is DomainError ? TResult : never)|DeclaredThrows<'action', BrokenPipe>>
     */
    public function tee(callable $action, ?string $name = null): self
    {
        /** @var callable(mixed): mixed $action */
        $stage = new TeeStage($action, $name);

        /** @var Pipeline<TIn, TOut, TErr|(TResult is DomainError ? TResult : never)|DeclaredThrows<'action', BrokenPipe>> */
        return new self($this->name, $this->inputType, [...$this->stages, $stage]);
    }

    /**
     * Adds a handler on the error track: it takes the domain errors its parameter names, and
     * returns a value (recovered) or a domain error; its exception becomes a BrokenPipe (unless
     * it declares it throws nothing). The errors it takes are gone, what it returns joins the value
     * or the error track.
     *
     * @template THandled of DomainError
     * @template TResult
     * @param callable(THandled): TResult $handler its first parameter names the errors it takes
     * @param string|null $name what people read for it (in the viewer), instead of its class or its types
     * @return Pipeline<TIn, TOut|(TResult is DomainError ? never : TResult), Exclude<TErr, THandled>|(TResult is DomainError ? TResult : never)|DeclaredThrows<'handler', BrokenPipe>>
     */
    public function pipeError(callable $handler, ?string $name = null): self
    {
        /** @var callable(DomainError): mixed $handler */
        $stage = new HandlerStage($handler, $name);

        /** @var Pipeline<TIn, TOut|(TResult is DomainError ? never : TResult), Exclude<TErr, THandled>|(TResult is DomainError ? TResult : never)|DeclaredThrows<'handler', BrokenPipe>> */
        return new self($this->name, $this->inputType, [...$this->stages, $stage]);
    }

    /**
     * The same pipeline under another name.
     *
     * @return Pipeline<TIn, TOut, TErr>
     */
    public function named(string $name): self
    {
        /** @var Pipeline<TIn, TOut, TErr> */
        return new self($name, $this->inputType, $this->stages);
    }

    /**
     * Runs it: the value it ends with, or the domain error. It declares it throws nothing: its
     * steps' exceptions are BrokenPipes, but for code that declared it throws nothing and threw
     * after all (that exception leaves, as it should).
     *
     * @throws void
     * @param TIn $input
     * @return TOut|TErr
     */
    public function __invoke(mixed $input): mixed
    {
        // @phpstan-ignore noThrow.mayThrow (run() turns every exception into a BrokenPipe but for one from code that declared it throws nothing, which is meant to leave)
        return $this->run($input);
    }

    /**
     * Runs it, telling the observer about every step and handler it goes through. Observing never
     * changes the run: an exception the observer throws is reported as a warning, and the observer
     * is told nothing more of this run.
     *
     * @param TIn $input
     * @return TOut|TErr
     */
    public function run(mixed $input, ?Observer $observer = null): mixed
    {
        try {
            $value = $this->track($input, Guarded::around($observer));
        } catch (Escaping $escaping) {
            throw $escaping->original;
        }
        /** @var TOut|TErr $value */
        $value = $value instanceof Failed ? $value->error : $value;

        return $value;
    }

    /**
     * @internal Runs it, the input on the value track (whatever its type): the value it ends with,
     * or the domain error it ends with as Failed.
     */
    public function track(mixed $input, ?Observer $observer): mixed
    {
        $value = $input;
        foreach ($this->stages as $stage) {
            $value = $stage->run($value, $observer);
        }

        return $value;
    }

    /** What it is: its name, what it takes, its steps and handlers in order. */
    public function describe(): PipelineDescription
    {
        return new PipelineDescription($this->name, $this->inputType->toString(), array_map(static fn (Stage $stage) => $stage->describe(), $this->stages));
    }

    /**
     * @internal what it takes, as a type: a handler pipeline takes the errors it matches
     *
     * @return Type<mixed>
     */
    public function inputType(): Type
    {
        return $this->inputType;
    }

    /**
     * @internal a pipeline of one stage: a construct
     *
     * @param Type<mixed> $inputType
     * @return Pipeline<mixed, mixed, DomainError>
     */
    public static function ofStage(string $name, Type $inputType, Stage $stage): self
    {
        return new self($name, $inputType, [$stage]);
    }
}
