<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Internal\AllStage;
use Turnout\Pipeline\Internal\ChooseStage;
use Turnout\Pipeline\Internal\ClassName;
use Turnout\Pipeline\Internal\EachStage;
use Turnout\Pipeline\Internal\Escaping;
use Turnout\Pipeline\Internal\Failed;
use Turnout\Pipeline\Internal\Guarded;
use Turnout\Pipeline\Internal\HandlerStage;
use Turnout\Pipeline\Internal\Stages;
use Turnout\Pipeline\Internal\StepStage;
use Turnout\Pipeline\Internal\TeeStage;
use Turnout\Pipeline\Internal\ValidateAllStage;
use Turnout\Pipeline\Internal\ValidateEachStage;
use Tkotosz\Types\Type;

/**
 * A pipeline: steps on the value track, handlers on the error track, run in order. PHPStan knows
 * what it takes (TIn), the value it gives (TOut) and every domain error it can end with (TErr),
 * growing as steps are added and shrinking as handlers recover (see the PHPStan extension that
 * comes with it).
 *
 * The constructs (`choose()`, `each()`, `all()`, `validateAll()`, `validateEach()`) are the few
 * ways a flow leaves a straight line. Each gives a pipeline, so it is a step itself and
 * constructs nest.
 *
 * @template-contravariant TIn
 * @template-covariant TOut
 * @template-covariant TErr of DomainError
 */
final readonly class Pipeline
{
    private function __construct(private Stages $stages)
    {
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
        return new self(new Stages($name ?? ClassName::shortIn($type->toString()), $type));
    }

    /**
     * Adds a step on the value track. Its return type is split into the next value and the domain
     * errors it can give; a step that throws gives a BrokenPipe, unless it declares it throws
     * nothing (`#[NoThrow]`, `@throws void`).
     *
     * @template TStep
     * @param callable(TOut): TStep $step a callable, or another pipeline
     * @param string|null $name what people read for it (in a picture of the pipeline), instead of its class or its types
     * @return Pipeline<TIn, Exclude<TStep, DomainError>, TErr|Extract<TStep, DomainError>|DeclaredThrows<'step', BrokenPipe>>
     */
    public function pipe(callable $step, ?string $name = null): self
    {
        /** @var callable(mixed): mixed $step */
        $stage = new StepStage($step instanceof self ? $step->stages : $step, $name);

        /** @var Pipeline<TIn, Exclude<TStep, DomainError>, TErr|Extract<TStep, DomainError>|DeclaredThrows<'step', BrokenPipe>> */
        return new self($this->stages->with($stage));
    }

    /**
     * Adds a dead-end action: it gets the value and the value goes on unchanged (sending a mail,
     * writing a log). A domain error it returns goes on the error track; an exception becomes a
     * BrokenPipe, unless it declares it throws nothing.
     *
     * @template TResult
     * @param callable(TOut): TResult $action a callable, or another pipeline
     * @param string|null $name what people read for it (in a picture of the pipeline), instead of its class or its types
     * @return Pipeline<TIn, TOut, TErr|Extract<TResult, DomainError>|DeclaredThrows<'action', BrokenPipe>>
     */
    public function tee(callable $action, ?string $name = null): self
    {
        /** @var callable(mixed): mixed $action */
        $stage = new TeeStage($action instanceof self ? $action->stages : $action, $name);

        /** @var Pipeline<TIn, TOut, TErr|Extract<TResult, DomainError>|DeclaredThrows<'action', BrokenPipe>> */
        return new self($this->stages->with($stage));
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
     * @param string|null $name what people read for it (in a picture of the pipeline), instead of its class or its types
     * @return Pipeline<TIn, TOut|Exclude<TResult, DomainError>, Exclude<TErr, THandled>|Extract<TResult, DomainError>|DeclaredThrows<'handler', BrokenPipe>>
     */
    public function pipeError(callable $handler, ?string $name = null): self
    {
        /** @var callable(DomainError): mixed $handler */
        $stage = new HandlerStage($handler instanceof self ? $handler->stages : $handler, $name);

        /** @var Pipeline<TIn, TOut|Exclude<TResult, DomainError>, Exclude<TErr, THandled>|Extract<TResult, DomainError>|DeclaredThrows<'handler', BrokenPipe>> */
        return new self($this->stages->with($stage));
    }

    /**
     * The same pipeline under another name.
     *
     * @return Pipeline<TIn, TOut, TErr>
     */
    public function named(string $name): self
    {
        /** @var Pipeline<TIn, TOut, TErr> */
        return new self($this->stages->named($name));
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
            $value = $this->stages->run($input, Guarded::around($observer));
        } catch (Escaping $escaping) {
            throw $escaping->original;
        }
        /** @var TOut|TErr $value */
        $value = $value instanceof Failed ? $value->error : $value;

        return $value;
    }

    /** What it is: its name, what it takes, its steps and handlers in order. */
    public function describe(): PipelineDescription
    {
        return $this->stages->describe();
    }

    /**
     * The first pipeline that takes the input: one whose guard step does not give NotAccepted.
     * When none does, NoneAccepted. Each choice is a pipeline, or what makes one: a callable taking
     * nothing (a class whose `__invoke()` returns its pipeline), called once, here.
     *
     * @template TChoiceIn
     * @template TChoiceOut
     * @template TChoiceErr of DomainError
     * @param Pipeline<TChoiceIn, TChoiceOut, TChoiceErr>|(callable(): Pipeline<TChoiceIn, TChoiceOut, TChoiceErr>) ...$choices
     * @return Pipeline<TChoiceIn, TChoiceOut, (TChoiceErr is NotAccepted ? never : TChoiceErr)|NoneAccepted>
     */
    public static function choose(self|callable ...$choices): self
    {
        if ($choices === []) {
            throw new \InvalidArgumentException('choose: give at least one pipeline');
        }
        $choices = array_map(static fn (self|callable $choice): Stages => self::made('choose', $choice)->stages, array_values($choices));

        /** @var Pipeline<TChoiceIn, TChoiceOut, (TChoiceErr is NotAccepted ? never : TChoiceErr)|NoneAccepted> */
        return new self(new Stages('choose', $choices[0]->inputType, [new ChooseStage($choices)]));
    }

    /**
     * A pipeline over every item of an iterable (an array with any keys, a collection, a
     * generator): the list of their values in the order the items came, or the error of the first
     * item that ends with one.
     *
     * @template TItemIn
     * @template TItemOut
     * @template TItemErr of DomainError
     * @param Pipeline<TItemIn, TItemOut, TItemErr>|(callable(): Pipeline<TItemIn, TItemOut, TItemErr>) $each the pipeline, or what makes it (as `choose()` takes)
     * @return Pipeline<iterable<TItemIn>, list<TItemOut>, TItemErr>
     */
    public static function each(self|callable $each): self
    {
        $item = self::made('each', $each)->stages;

        /** @var Pipeline<iterable<TItemIn>, list<TItemOut>, TItemErr> */
        return new self(new Stages('each ' . $item->name, Type::iterableOf($item->inputType), [new EachStage($item)]));
    }

    /**
     * Several pipelines on the same input, each under a name (`all(['user' => $findUser, 'orders' =>
     * $findOrders])`), run in order: their values by name (`array{user: User, orders: Orders}`), for
     * the next step to use. The first part that ends with an error gives that error. It takes what
     * every part takes: each part gets the same input.
     *
     * @template TParts of non-empty-array<string, Pipeline<never, mixed, DomainError>>
     * @param TParts $parts by name
     * @return Pipeline<IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>, TemplateTypes<TParts, Pipeline, 'TOut'>, template-type<value-of<TParts>, Pipeline, 'TErr'>>
     */
    public static function all(array $parts): self
    {
        $parts = self::partsByName('all', $parts);

        /** @var Pipeline<IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>, TemplateTypes<TParts, Pipeline, 'TOut'>, template-type<value-of<TParts>, Pipeline, 'TErr'>> */
        return new self(new Stages('all', $parts[array_key_first($parts)]->inputType, [new AllStage($parts)]));
    }

    /**
     * Like `all()`, but every part runs whatever fails: their values by name when all succeed;
     * otherwise an Invalid holding every part's error by the part's name (applicative
     * validation). A BrokenPipe is given as it is; no Invalid when no part can give a domain error.
     *
     * @template TParts of non-empty-array<string, Pipeline<never, mixed, DomainError>>
     * @param TParts $parts by name
     * @return Pipeline<IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>, TemplateTypes<TParts, Pipeline, 'TOut'>, (template-type<value-of<TParts>, Pipeline, 'TErr'> is BrokenPipe ? never : Invalid<Exclude<template-type<value-of<TParts>, Pipeline, 'TErr'>, BrokenPipe>>)|(BrokenPipe&template-type<value-of<TParts>, Pipeline, 'TErr'>)>
     */
    public static function validateAll(array $parts): self
    {
        $parts = self::partsByName('validateAll', $parts);

        /** @var Pipeline<IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>, TemplateTypes<TParts, Pipeline, 'TOut'>, (template-type<value-of<TParts>, Pipeline, 'TErr'> is BrokenPipe ? never : Invalid<Exclude<template-type<value-of<TParts>, Pipeline, 'TErr'>, BrokenPipe>>)|(BrokenPipe&template-type<value-of<TParts>, Pipeline, 'TErr'>)> */
        return new self(new Stages('validate all', $parts[array_key_first($parts)]->inputType, [new ValidateAllStage($parts)]));
    }

    /**
     * Like `each()`, but every item runs whatever fails: the list of their values, or an Invalid
     * holding every item's error by the item's position (0, 1, 2, … in the order they came). A
     * BrokenPipe is given as it is.
     *
     * @template TItemIn
     * @template TItemOut
     * @template TItemErr of DomainError
     * @param Pipeline<TItemIn, TItemOut, TItemErr>|(callable(): Pipeline<TItemIn, TItemOut, TItemErr>) $each the pipeline, or what makes it (as `choose()` takes)
     * @return Pipeline<iterable<TItemIn>, list<TItemOut>, Invalid<(TItemErr is BrokenPipe ? never : TItemErr)>|BrokenPipe>
     */
    public static function validateEach(self|callable $each): self
    {
        $item = self::made('validateEach', $each)->stages;

        /** @var Pipeline<iterable<TItemIn>, list<TItemOut>, Invalid<(TItemErr is BrokenPipe ? never : TItemErr)>|BrokenPipe> */
        return new self(new Stages('validate each ' . $item->name, Type::iterableOf($item->inputType), [new ValidateEachStage($item)]));
    }

    /**
     * A pipeline given, or the one a maker gives (a callable taking nothing); anything else is an
     * error naming it (PHPStan checks it; this, for code it does not see).
     *
     * @param Pipeline<mixed, mixed, DomainError>|callable $pipeline
     * @return Pipeline<mixed, mixed, DomainError>
     */
    private static function made(string $construct, self|callable $pipeline): self
    {
        if ($pipeline instanceof self) {
            return $pipeline;
        }
        $made = $pipeline();
        if (!$made instanceof self) {
            throw new \InvalidArgumentException(sprintf('%s: %s makes %s, not a pipeline', $construct, ClassName::short(get_debug_type($pipeline)), get_debug_type($made)));
        }

        return $made;
    }

    /**
     * The parts' stages, every part named (PHPStan checks it; this, for code it does not see).
     *
     * @param array<mixed> $parts
     * @return non-empty-array<string, Stages>
     */
    private static function partsByName(string $construct, array $parts): array
    {
        $named = [];
        foreach ($parts as $name => $part) {
            if (!is_string($name) || !$part instanceof self) {
                throw new \InvalidArgumentException("$construct: give the parts by name, as in $construct(['user' => \$findUser, 'orders' => \$findOrders])");
            }
            $named[$name] = $part->stages;
        }
        if ($named === []) {
            throw new \InvalidArgumentException("$construct: give at least one part");
        }

        return $named;
    }
}
