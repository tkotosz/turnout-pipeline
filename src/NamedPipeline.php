<?php

declare(strict_types=1);

namespace Turnout;

use Turnout\Internal\StepStage;
use Turnout\Internal\TeeStage;

/**
 * A pipeline with a name and no step yet, so with no input yet: its first step decides what the
 * pipeline takes. Started by `Pipeline::named()`; `pipe()` or `tee()` gives the pipeline.
 */
final readonly class NamedPipeline
{
    /** @internal started by Pipeline::named() */
    public function __construct(private string $name)
    {
    }

    /**
     * Adds the first step: the pipeline takes what it takes (its first parameter, as written in
     * PHPDoc when there). Its return type is split into the next value and the domain errors it
     * can give; a step that throws gives a BrokenPipe, unless it declares it throws nothing
     * (`#[NoThrow]`, `@throws void`).
     *
     * @template TIn
     * @template TStep
     * @param callable(TIn): TStep $step a callable, another pipeline, or a construct
     * @param string|null $name what people read for it (in the viewer), instead of its class or its types
     * @return Pipeline<TIn, (TStep is DomainError ? never : TStep), (TStep is DomainError ? TStep : never)|DeclaredThrows<'step', BrokenPipe>>
     */
    public function pipe(callable $step, ?string $name = null): Pipeline
    {
        /** @var callable(mixed): mixed $step */
        $stage = new StepStage($step, $name);

        /** @var Pipeline<TIn, (TStep is DomainError ? never : TStep), (TStep is DomainError ? TStep : never)|DeclaredThrows<'step', BrokenPipe>> */
        return Pipeline::ofStage($this->name, $stage->describe()->input, $stage);
    }

    /**
     * Adds a dead-end action as the first step: the pipeline takes what it takes, and the value
     * goes on unchanged. A domain error it returns goes on the error track; an exception becomes a
     * BrokenPipe, unless it declares it throws nothing.
     *
     * @template TIn
     * @template TResult
     * @param callable(TIn): TResult $action
     * @param string|null $name what people read for it (in the viewer), instead of its class or its types
     * @return Pipeline<TIn, TIn, (TResult is DomainError ? TResult : never)|DeclaredThrows<'action', BrokenPipe>>
     */
    public function tee(callable $action, ?string $name = null): Pipeline
    {
        /** @var callable(mixed): mixed $action */
        $stage = new TeeStage($action, $name);

        /** @var Pipeline<TIn, TIn, (TResult is DomainError ? TResult : never)|DeclaredThrows<'action', BrokenPipe>> */
        return Pipeline::ofStage($this->name, $stage->describe()->input, $stage);
    }
}
