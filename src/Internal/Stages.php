<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Closure;
use Tkotosz\Types\Type;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Observer;

/**
 * @internal A pipeline as it runs: its name, the type it takes, its stages in order. It has no
 * generics: the types are on Pipeline, which holds one of these. A stage running a nested
 * pipeline holds that pipeline's Stages. A pipeline a class makes, named by class in a construct,
 * is one of these too until it is resolved: no stages, the class kept.
 */
final readonly class Stages
{
    /** @var list<class-string> */
    private array $unresolved;

    /**
     * @param Type<mixed> $inputType
     * @param list<Stage> $stages
     * @param bool $named whether its name was given (named()), so a construct first in it does not name it
     * @param class-string|null $maker the class that makes this pipeline, until it is resolved
     * @param class-string|null $by the class that made it (or will): for its description
     */
    public function __construct(
        public string $name,
        public Type $inputType,
        private array $stages = [],
        private bool $named = false,
        private ?string $maker = null,
        private ?string $by = null,
    ) {
        $this->unresolved = $maker !== null
            ? [$maker]
            : self::together(array_map(static fn (Stage $stage): array => $stage->unresolved(), $stages));
    }

    /**
     * The pipeline a class makes, until it is resolved: named after the class, taking anything.
     *
     * @param class-string $class
     */
    public static function madeBy(string $class): self
    {
        return new self(ClassName::short($class), Type::mixed(), maker: $class, by: $class);
    }

    /**
     * Each class once, in the order first named.
     *
     * @param list<list<class-string>> $lists
     * @return list<class-string>
     */
    public static function together(array $lists): array
    {
        return array_values(array_unique(array_merge(...$lists)));
    }

    /** The same stages, and one more at the end. */
    public function with(Stage $stage): self
    {
        return new self(
            $this->name,
            $this->inputType,
            [...$this->stages, $stage],
            $this->named,
            $this->maker,
            $this->by,
        );
    }

    /** The same stages under another name. */
    public function named(string $name): self
    {
        return new self($name, $this->inputType, $this->stages, true, $this->maker, $this->by);
    }

    /**
     * The same stages, made by a class (an object's, whose `__invoke()` returned them); a
     * closure, or a class already known, changes nothing.
     */
    public function by(callable $maker): self
    {
        if ($this->by !== null || !is_object($maker) || $maker instanceof Closure) {
            return $this;
        }

        return new self($this->name, $this->inputType, $this->stages, $this->named, $this->maker, $maker::class);
    }

    /**
     * Runs them in order, the input on the value track (whatever its type): the value they end
     * with, or the domain error they end with as Failed.
     */
    public function run(mixed $input, ?Observer $observer, ?Answers $answers): mixed
    {
        $value = $input;
        foreach ($this->stages as $stage) {
            $value = $stage->run($value, $observer, $answers);
        }

        return $value;
    }

    /** What it is: its name, what it takes, its steps and handlers in order. */
    public function describe(): PipelineDescription
    {
        return new PipelineDescription(
            $this->name,
            $this->inputType->toString(),
            array_map(static fn (Stage $stage) => $stage->describe(), $this->stages),
            $this->by,
            ...Callables::madeAt($this->by),
        );
    }

    /** @return list<class-string> the classes it names, still to be resolved, nested ones included */
    public function unresolved(): array
    {
        return $this->unresolved;
    }

    /**
     * The same pipeline with every class it names replaced by its object, and every pipeline a
     * class makes made; itself when it names none. A construct first in it gives it its name
     * and what it takes again, from the pipelines it holds now.
     */
    public function resolve(Resolving $resolving): self
    {
        if ($this->unresolved === []) {
            return $this;
        }
        if ($this->maker !== null) {
            $made = $resolving->made($this->maker);

            return $this->named ? $made->named($this->name) : $made;
        }
        $stages = array_map(static fn (Stage $stage): Stage => $stage->resolve($resolving), $this->stages);
        $first = $stages[0] ?? null;
        if ($first instanceof Construct) {
            return new self(
                $this->named ? $this->name : $first->name(),
                $first->inputType(),
                $stages,
                $this->named,
                by: $this->by,
            );
        }

        return new self($this->name, $this->inputType, $stages, $this->named, by: $this->by);
    }
}
