<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Closure;
use Generator;
use InvalidArgumentException;
use LogicException;
use Tkotosz\Types\Type;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Internal\AllStage;
use Turnout\Pipeline\Internal\AnsweringStage;
use Turnout\Pipeline\Internal\Callables;
use Turnout\Pipeline\Internal\ChooseStage;
use Turnout\Pipeline\Internal\ClassName;
use Turnout\Pipeline\Internal\Construct;
use Turnout\Pipeline\Internal\EachStage;
use Turnout\Pipeline\Internal\Escaping;
use Turnout\Pipeline\Internal\Failed;
use Turnout\Pipeline\Internal\Guarded;
use Turnout\Pipeline\Internal\HandlerStage;
use Turnout\Pipeline\Internal\NamedStage;
use Turnout\Pipeline\Internal\Resolving;
use Turnout\Pipeline\Internal\Stages;
use Turnout\Pipeline\Internal\StepStage;
use Turnout\Pipeline\Internal\TeeStage;
use Turnout\Pipeline\Internal\ValidateAllStage;
use Turnout\Pipeline\Internal\ValidateEachStage;

/**
 * A pipeline: steps on the value track, handlers on the error track, run in order. PHPStan knows
 * what it takes (TIn), the value it gives (TOut) and every domain error it can end with (TErr),
 * growing as steps are added and shrinking as handlers recover (see the PHPStan extension that
 * comes with it).
 *
 * The constructs (`choose()`, `each()`, `all()`, `validateAll()`, `validateEach()`, and
 * `answering()`, which gives a pipeline answers of its own) are the few ways a flow leaves a
 * straight line. Each gives a pipeline, so it is a step itself and
 * constructs nest.
 *
 * A step, a handler or a pipeline may be named by its class (`->pipe(SaveUser::class)`): the
 * pipeline then holds the class until `resolve()` is given what makes the objects (a container).
 * A class whose `__invoke()` takes nothing and returns a Pipeline makes one: named, it stands for
 * the pipeline it makes.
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
     * @throws InvalidArgumentException when a class string names no class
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
     * nothing (`#[NoThrow]`, `@throws void`). A step marked #[Effects] declares a generator
     * yielding effects: what it gives is what the generator returns (the PHPStan extension checks
     * the mark and the type agree).
     *
     * @template TStep
     * @param (callable(TOut): TStep)|class-string $step a callable, another pipeline, or a class: a step or one
     *     that makes a pipeline (see resolve())
     * @param string|null $name what people read for it (in a picture of the pipeline), instead of its class or
     *     its types
     * @return Pipeline<
     *     TIn,
     *     Exclude<
     *         (TStep is Generator<mixed, Effect<*>, mixed, mixed>
     *             ? template-type<TStep, Generator, 'TReturn'>
     *             : TStep),
     *         DomainError
     *     >,
     *     TErr|Extract<
     *         (TStep is Generator<mixed, Effect<*>, mixed, mixed>
     *             ? template-type<TStep, Generator, 'TReturn'>
     *             : TStep),
     *         DomainError
     *     >|DeclaredThrows<'step', BrokenPipe>
     * >
     */
    public function pipe(callable|string $step, ?string $name = null): self
    {
        /** @var (callable(mixed): mixed)|class-string $step */
        $stage = self::namedByClass('pipe', $step)
            ? new NamedStage('step', $step, $name)
            : new StepStage($step instanceof self ? $step->stages : $step, $name);

        /**
         * @var Pipeline<
         *     TIn,
         *     Exclude<
         *         (TStep is Generator<mixed, Effect<*>, mixed, mixed>
         *             ? template-type<TStep, Generator, 'TReturn'>
         *             : TStep),
         *         DomainError
         *     >,
         *     TErr|Extract<
         *         (TStep is Generator<mixed, Effect<*>, mixed, mixed>
         *             ? template-type<TStep, Generator, 'TReturn'>
         *             : TStep),
         *         DomainError
         *     >|DeclaredThrows<'step', BrokenPipe>
         * >
         */
        return new self($this->stages->with($stage));
    }

    /**
     * Adds a dead-end action: it gets the value and the value goes on unchanged (sending a mail,
     * writing a log). A domain error it returns goes on the error track; an exception becomes a
     * BrokenPipe, unless it declares it throws nothing.
     *
     * @template TResult
     * @param (callable(TOut): TResult)|class-string $action a callable, another pipeline, or a class (as `pipe()`
     *     takes)
     * @param string|null $name what people read for it (in a picture of the pipeline), instead of its class or
     *     its types
     * @return Pipeline<
     *     TIn,
     *     TOut,
     *     TErr|Extract<
     *         (TResult is Generator<mixed, Effect<*>, mixed, mixed>
     *             ? template-type<TResult, Generator, 'TReturn'>
     *             : TResult),
     *         DomainError
     *     >|DeclaredThrows<'action', BrokenPipe>
     * >
     */
    public function tee(callable|string $action, ?string $name = null): self
    {
        /** @var (callable(mixed): mixed)|class-string $action */
        $stage = self::namedByClass('tee', $action)
            ? new NamedStage('tee', $action, $name)
            : new TeeStage($action instanceof self ? $action->stages : $action, $name);

        /**
         * @var Pipeline<
         *     TIn,
         *     TOut,
         *     TErr|Extract<
         *         (TResult is Generator<mixed, Effect<*>, mixed, mixed>
         *             ? template-type<TResult, Generator, 'TReturn'>
         *             : TResult),
         *         DomainError
         *     >|DeclaredThrows<'action', BrokenPipe>
         * >
         */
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
     * @param (callable(THandled): TResult)|class-string $handler its first parameter names the errors it takes; or
     *     a class (as `pipe()` takes)
     * @param string|null $name what people read for it (in a picture of the pipeline), instead of its class or
     *     its types
     * @return Pipeline<
     *     TIn,
     *     TOut|Exclude<
     *         (TResult is Generator<mixed, Effect<*>, mixed, mixed>
     *             ? template-type<TResult, Generator, 'TReturn'>
     *             : TResult),
     *         DomainError
     *     >,
     *     Exclude<TErr, THandled>|Extract<
     *         (TResult is Generator<mixed, Effect<*>, mixed, mixed>
     *             ? template-type<TResult, Generator, 'TReturn'>
     *             : TResult),
     *         DomainError
     *     >|DeclaredThrows<'handler', BrokenPipe>
     * >
     */
    public function pipeError(callable|string $handler, ?string $name = null): self
    {
        /** @var (callable(DomainError): mixed)|class-string $handler */
        $stage = self::namedByClass('pipeError', $handler)
            ? new NamedStage('handler', $handler, $name)
            : new HandlerStage($handler instanceof self ? $handler->stages : $handler, $name);

        /**
         * @var Pipeline<
         *     TIn,
         *     TOut|Exclude<
         *         (TResult is Generator<mixed, Effect<*>, mixed, mixed>
         *             ? template-type<TResult, Generator, 'TReturn'>
         *             : TResult),
         *         DomainError
         *     >,
         *     Exclude<TErr, THandled>|Extract<
         *         (TResult is Generator<mixed, Effect<*>, mixed, mixed>
         *             ? template-type<TResult, Generator, 'TReturn'>
         *             : TResult),
         *         DomainError
         *     >|DeclaredThrows<'handler', BrokenPipe>
         * >
         */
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
     * after all (that exception leaves, as it should), and for a pipeline not resolved yet (a
     * LogicException, see run()).
     *
     * @throws void
     * @param TIn $input
     * @return TOut|TErr
     */
    public function __invoke(mixed $input): mixed
    {
        /* @phpstan-ignore noThrow.mayThrow (run() turns every exception into a BrokenPipe but for one from code that
           declared it throws nothing, which is meant to leave) */
        return $this->run($input);
    }

    /**
     * Runs it, telling the observer about every step and handler it goes through. Observing never
     * changes the run: an exception the observer throws is reported as a warning, and the observer
     * is told nothing more of this run. A step marked #[Effects] yields effects (progress reports,
     * questions): the answers given answer them; with none, every answer is null. A pipeline naming classes not
     * resolved yet does not run: a LogicException names them (a mistake, like a missing dependency; see
     * resolve()).
     *
     * @param TIn $input
     * @return TOut|TErr
     */
    public function run(mixed $input, ?Observer $observer = null, ?Answers $answers = null): mixed
    {
        $unresolved = $this->stages->unresolved();
        if ($unresolved !== []) {
            throw new LogicException(sprintf(
                '%s: %s %s named by class: resolve() the pipeline first',
                $this->stages->name,
                implode(', ', array_map(ClassName::short(...), $unresolved)),
                count($unresolved) === 1 ? 'is' : 'are',
            ));
        }
        try {
            $value = $this->stages->run($input, Guarded::around($observer), $answers);
        } catch (Escaping $escaping) {
            throw $escaping->original;
        }
        /** @var TOut|TErr $value */
        $value = $value instanceof Failed ? $value->error : $value;

        return $value;
    }

    /**
     * The same pipeline with each class it names replaced by the object the resolver gives for
     * it, and each class that makes a pipeline by that pipeline, resolved in turn: ready to run.
     * The resolver is asked once for each class (a container's get(), or `fn (string $class) =>
     * new $class()`). A pipeline naming no class is given back as it is.
     *
     * @param callable(class-string): object $resolver
     * @return Pipeline<TIn, TOut, TErr>
     * @throws InvalidArgumentException when the resolver gives an object of another class, or a class makes
     *     something else than a pipeline
     * @throws LogicException when a class makes a pipeline naming that class again
     */
    public function resolve(callable $resolver): self
    {
        if ($this->stages->unresolved() === []) {
            return $this;
        }
        $resolving = new Resolving(
            Closure::fromCallable($resolver),
            static fn (callable $maker): Stages => self::made('resolve', $maker)->stages->by($maker),
        );

        /** @var Pipeline<TIn, TOut, TErr> */
        return new self($this->stages->resolve($resolving));
    }

    /**
     * The classes it names that are still to be resolved (see resolve()), nested ones included,
     * each once; none for a pipeline built from objects, or resolved.
     *
     * @return list<class-string>
     */
    public function unresolved(): array
    {
        return $this->stages->unresolved();
    }

    /** What it is: its name, what it takes, its steps and handlers in order. */
    public function describe(): PipelineDescription
    {
        return $this->stages->describe();
    }

    /**
     * The first pipeline that takes the input: one whose guard step does not give NotAccepted.
     * When none does, NoneAccepted. Each choice is a pipeline, or what makes one: a callable taking
     * nothing (a class whose `__invoke()` returns its pipeline), called once, here; or such a
     * class named, made when the pipeline is resolved.
     *
     * @template TChoiceIn
     * @template TChoiceOut
     * @template TChoiceErr of DomainError
     * @param Pipeline<TChoiceIn, TChoiceOut, TChoiceErr>
     *     |(callable(): Pipeline<TChoiceIn, TChoiceOut, TChoiceErr>)
     *     |class-string ...$choices
     * @return Pipeline<TChoiceIn, TChoiceOut, (TChoiceErr is NotAccepted ? never : TChoiceErr)|NoneAccepted>
     */
    public static function choose(self|callable|string ...$choices): self
    {
        if ($choices === []) {
            throw new InvalidArgumentException('choose: give at least one pipeline');
        }
        $choices = array_map(
            static fn (self|callable|string $choice): Stages => self::stagesOf('choose', $choice),
            array_values($choices),
        );

        /** @var Pipeline<TChoiceIn, TChoiceOut, (TChoiceErr is NotAccepted ? never : TChoiceErr)|NoneAccepted> */
        return self::of(new ChooseStage($choices, ...self::calledAt()));
    }

    /**
     * A pipeline over every item of an iterable (an array with any keys, a collection, a
     * generator): the list of their values in the order the items came, or the error of the first
     * item that ends with one.
     *
     * @template TItemIn
     * @template TItemOut
     * @template TItemErr of DomainError
     * @param Pipeline<TItemIn, TItemOut, TItemErr>
     *     |(callable(): Pipeline<TItemIn, TItemOut, TItemErr>)
     *     |class-string $each the pipeline, or what makes it (as `choose()` takes)
     * @return Pipeline<iterable<TItemIn>, list<TItemOut>, TItemErr>
     */
    public static function each(self|callable|string $each): self
    {
        /** @var Pipeline<iterable<TItemIn>, list<TItemOut>, TItemErr> */
        return self::of(new EachStage(self::stagesOf('each', $each), ...self::calledAt()));
    }

    /**
     * Several pipelines on the same input, each under a name (`all(['user' => $findUser, 'orders' =>
     * $findOrders])`), run in order: their values by name (`array{user: User, orders: Orders}`), for
     * the next step to use; or, with `into`, an object of that class made of them, each value given
     * to the constructor's parameter of its name (`into: UserWithOrders::class`). The first part that
     * ends with an error gives that error; an exception from the constructor is a BrokenPipe. It
     * takes what every part takes: each part gets the same input.
     *
     * @template TParts of non-empty-array<string, Pipeline<never, mixed, DomainError>>
     * @template TInto of object
     * @param TParts $parts by name: pipelines, or classes that make them (as `choose()` takes; PHPStan reads those
     *     with the library's extension)
     * @param class-string<TInto>|null $into the class their values are made into, by name
     * @return ($into is null
     *     ? Pipeline<
     *         IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>,
     *         TemplateTypes<TParts, Pipeline, 'TOut'>,
     *         template-type<value-of<TParts>, Pipeline, 'TErr'>
     *     >
     *     : Pipeline<
     *         IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>,
     *         TInto,
     *         template-type<value-of<TParts>, Pipeline, 'TErr'>|BrokenPipe
     *     >)
     */
    public static function all(array $parts, ?string $into = null): self
    {
        /**
         * @var Pipeline<
         *     IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>,
         *     TemplateTypes<TParts, Pipeline, 'TOut'>,
         *     template-type<value-of<TParts>, Pipeline, 'TErr'>
         * >|Pipeline<
         *     IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>,
         *     TInto,
         *     template-type<value-of<TParts>, Pipeline, 'TErr'>|BrokenPipe
         * >
         */
        return self::of(new AllStage(self::partsByName('all', $parts), self::into('all', $into), ...self::calledAt()));
    }

    /**
     * Like `all()`, but every part runs whatever fails: their values by name when all succeed (or,
     * with `into`, an object of that class made of them, by name: `into: ValidSignUp::class`);
     * otherwise an Invalid holding every part's error by the part's name (applicative
     * validation). A BrokenPipe is given as it is; no Invalid when no part can give a domain error.
     * An exception from the constructor is a BrokenPipe.
     *
     * @template TParts of non-empty-array<string, Pipeline<never, mixed, DomainError>>
     * @template TInto of object
     * @param TParts $parts by name: pipelines, or classes that make them (as `choose()` takes; PHPStan reads those
     *     with the library's extension)
     * @param class-string<TInto>|null $into the class their values are made into, by name
     * @return ($into is null
     *     ? Pipeline<
     *         IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>,
     *         TemplateTypes<TParts, Pipeline, 'TOut'>,
     *         (template-type<value-of<TParts>, Pipeline, 'TErr'> is BrokenPipe
     *             ? never
     *             : Invalid<Exclude<template-type<value-of<TParts>, Pipeline, 'TErr'>, BrokenPipe>>)
     *         |(BrokenPipe&template-type<value-of<TParts>, Pipeline, 'TErr'>)
     *     >
     *     : Pipeline<
     *         IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>,
     *         TInto,
     *         (template-type<value-of<TParts>, Pipeline, 'TErr'> is BrokenPipe
     *             ? never
     *             : Invalid<Exclude<template-type<value-of<TParts>, Pipeline, 'TErr'>, BrokenPipe>>)
     *         |BrokenPipe
     *     >)
     */
    public static function validateAll(array $parts, ?string $into = null): self
    {
        /**
         * @var Pipeline<
         *     IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>,
         *     TemplateTypes<TParts, Pipeline, 'TOut'>,
         *     (template-type<value-of<TParts>, Pipeline, 'TErr'> is BrokenPipe
         *         ? never
         *         : Invalid<Exclude<template-type<value-of<TParts>, Pipeline, 'TErr'>, BrokenPipe>>)
         *     |(BrokenPipe&template-type<value-of<TParts>, Pipeline, 'TErr'>)
         * >|Pipeline<
         *     IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>,
         *     TInto,
         *     (template-type<value-of<TParts>, Pipeline, 'TErr'> is BrokenPipe
         *         ? never
         *         : Invalid<Exclude<template-type<value-of<TParts>, Pipeline, 'TErr'>, BrokenPipe>>)
         *     |BrokenPipe
         * >
         */
        return self::of(new ValidateAllStage(
            self::partsByName('validateAll', $parts),
            self::into('validateAll', $into),
            ...self::calledAt(),
        ));
    }

    /**
     * Like `each()`, but every item runs whatever fails: the list of their values, or an Invalid
     * holding every item's error by the item's position (0, 1, 2, … in the order they came). A
     * BrokenPipe is given as it is.
     *
     * @template TItemIn
     * @template TItemOut
     * @template TItemErr of DomainError
     * @param Pipeline<TItemIn, TItemOut, TItemErr>
     *     |(callable(): Pipeline<TItemIn, TItemOut, TItemErr>)
     *     |class-string $each the pipeline, or what makes it (as `choose()` takes)
     * @return Pipeline<
     *     iterable<TItemIn>,
     *     list<TItemOut>,
     *     Invalid<(TItemErr is BrokenPipe ? never : TItemErr)>|BrokenPipe
     * >
     */
    public static function validateEach(self|callable|string $each): self
    {
        /**
         * @var Pipeline<
         *     iterable<TItemIn>,
         *     list<TItemOut>,
         *     Invalid<(TItemErr is BrokenPipe ? never : TItemErr)>|BrokenPipe
         * >
         */
        return self::of(new ValidateEachStage(self::stagesOf('validateEach', $each), ...self::calledAt()));
    }

    /**
     * A pipeline whose steps' questions (effects, see #[Effects]) are answered here: the answers
     * function is given the input and makes the answers (`Answer::to(...)`, each for one kind of
     * effect); the pipeline then runs on the same input. An effect none of them is for (a progress
     * report, another question) goes on to the answers of the run: the console's, a test's, an
     * enclosing `answering()`'s; one they are for is theirs, null (not answered) included. It gives
     * what the pipeline gives. An endpoint answers its
     * questions from its own request this way:
     *
     *     Pipeline::answering(ConfirmFromRequest::class, $deleteWhatTheRequestConfirms)
     *
     * The answers function is called once each time the construct runs, before the pipeline; an
     * exception from it is a BrokenPipe, as a step's is.
     *
     * @template TAnsweredIn
     * @template TAnsweredOut
     * @template TAnsweredErr of DomainError
     * @param (callable(TAnsweredIn): list<Answer<*>>)|class-string $answers a callable, or a class with such an
     *     `__invoke()` (made when the pipeline is resolved, as a step named by class is)
     * @param Pipeline<TAnsweredIn, TAnsweredOut, TAnsweredErr>
     *     |(callable(): Pipeline<TAnsweredIn, TAnsweredOut, TAnsweredErr>)
     *     |class-string $pipeline the pipeline, or what makes it (as `choose()` takes)
     * @return Pipeline<TAnsweredIn, TAnsweredOut, TAnsweredErr|DeclaredThrows<'answers', BrokenPipe>>
     */
    public static function answering(callable|string $answers, self|callable|string $pipeline): self
    {
        self::makesAnswers($answers);

        /** @var Pipeline<TAnsweredIn, TAnsweredOut, TAnsweredErr|DeclaredThrows<'answers', BrokenPipe>> */
        return self::of(
            new AnsweringStage(self::stagesOf('answering', $pipeline), $answers, null, ...self::calledAt()),
        );
    }

    /**
     * Where a construct is written: the file and line of the call to `choose()`, `all()`, … (the
     * frame before the construct's own), for its description.
     *
     * @return array{file: ?string, line: ?int}
     */
    private static function calledAt(): array
    {
        $call = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [];

        return ['file' => $call['file'] ?? null, 'line' => $call['line'] ?? null];
    }

    /**
     * A pipeline whose only stage is a construct's: named and taking what the construct says.
     *
     * @return Pipeline<mixed, mixed, DomainError>
     */
    private static function of(Construct $construct): self
    {
        return new self(new Stages($construct->name(), $construct->inputType(), [$construct]));
    }

    /**
     * Whether a step, an action or a handler is named by its class: a class with `__invoke()`. A
     * string naming no class must be a callable (a function's name). Errors name what is wrong
     * (PHPStan checks it; this, for code it does not see).
     *
     * @phpstan-assert-if-true class-string $given
     * @phpstan-assert-if-false callable $given
     */
    private static function namedByClass(string $method, callable|string $given): bool
    {
        if (Callables::isClass($given)) {
            if (!method_exists($given, '__invoke')) {
                throw new InvalidArgumentException(sprintf(
                    '%s: %s has no __invoke(): it is no step, and makes no pipeline',
                    $method,
                    ClassName::short($given),
                ));
            }

            return true;
        }
        if (!is_callable($given)) {
            throw new InvalidArgumentException(
                sprintf("%s: '%s' names no class, and is no callable", $method, $given),
            );
        }

        return false;
    }

    /**
     * Checks what `answering()` is given to make the answers: a callable, or a class with
     * `__invoke()`. Errors name what is wrong (PHPStan checks it; this, for code it does not see).
     */
    private static function makesAnswers(callable|string $answers): void
    {
        if (Callables::isClass($answers)) {
            if (!method_exists($answers, '__invoke')) {
                throw new InvalidArgumentException(sprintf(
                    'answering: %s has no __invoke(): it makes no answers',
                    ClassName::short($answers),
                ));
            }

            return;
        }
        if (!is_callable($answers)) {
            throw new InvalidArgumentException(
                sprintf("answering: '%s' names no class, and is no callable", $answers),
            );
        }
    }

    /**
     * The stages of a pipeline given, of the one a maker gives, or of the one a class named makes
     * (held until resolved).
     *
     * @param Pipeline<mixed, mixed, DomainError>|callable|string $pipeline
     */
    private static function stagesOf(string $construct, self|callable|string $pipeline): Stages
    {
        if (Callables::isClass($pipeline)) {
            if (!Callables::makesAPipeline($pipeline)) {
                throw new InvalidArgumentException(sprintf(
                    '%s: %s makes no pipeline: its __invoke() must take nothing and return a Pipeline',
                    $construct,
                    ClassName::short($pipeline),
                ));
            }

            return Stages::madeBy($pipeline);
        }
        if (is_string($pipeline) && !is_callable($pipeline)) {
            throw new InvalidArgumentException(
                sprintf("%s: '%s' names no class, and is no callable", $construct, $pipeline),
            );
        }

        $stages = self::made($construct, $pipeline)->stages;

        return $pipeline instanceof self ? $stages : $stages->by($pipeline);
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
            throw new InvalidArgumentException(sprintf(
                '%s: %s makes %s, not a pipeline',
                $construct,
                ClassName::short(get_debug_type($pipeline)),
                get_debug_type($made),
            ));
        }

        return $made;
    }

    /**
     * The class a construct's values are made into, checked when the pipeline is built: a class
     * that does not exist is refused there, not at the first run.
     *
     * @param class-string|null $into
     * @return class-string|null
     */
    private static function into(string $construct, ?string $into): ?string
    {
        if ($into !== null && !class_exists($into)) {
            throw new InvalidArgumentException("$construct(into: $into): no such class");
        }

        return $into;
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
            if (!is_string($name) || !($part instanceof self || Callables::isClass($part))) {
                throw new InvalidArgumentException(
                    "$construct: give the parts by name, "
                    . "as in $construct(['user' => \$findUser, 'orders' => \$findOrders])",
                );
            }
            $named[$name] = self::stagesOf($construct, $part);
        }
        if ($named === []) {
            throw new InvalidArgumentException("$construct: give at least one part");
        }

        return $named;
    }
}
