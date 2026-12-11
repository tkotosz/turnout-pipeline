<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

/**
 * @internal One resolve() of a pipeline: the object for each class name, asked of the resolver
 * once; the stages each maker makes, made once and resolved in turn.
 */
final class Resolving
{
    /** @var array<class-string, object> */
    private array $objects = [];

    /** @var array<class-string, Stages> */
    private array $made = [];

    /**
     * @var list<class-string> the makers started: one made is found in $made first, so one listed
     *                         here and not made yet is being made (a pipeline naming its own maker
     *                         would never end). A resolve() that fails is over: nothing is left to clean.
     */
    private array $making = [];

    /**
     * @param \Closure(class-string): mixed $resolver what resolve() was given
     * @param \Closure(callable): Stages $make calls a maker: the stages of the pipeline it makes
     */
    public function __construct(private readonly \Closure $resolver, private readonly \Closure $make)
    {
    }

    /**
     * The object for a step, an action or a handler named by class.
     *
     * @param class-string $class a class with __invoke()
     */
    public function callable(string $class): callable
    {
        $object = $this->object($class);
        if (!is_callable($object)) {
            throw new \LogicException(sprintf('resolve: %s has no __invoke()', $class));
        }

        return $object;
    }

    /**
     * The stages of the pipeline a class makes, resolved.
     *
     * @param class-string $class
     */
    public function made(string $class): Stages
    {
        if (isset($this->made[$class])) {
            return $this->made[$class];
        }
        if (in_array($class, $this->making, true)) {
            throw new \LogicException(sprintf(
                'resolve: %s makes a pipeline that names %s itself',
                ClassName::short($class),
                ClassName::short($class),
            ));
        }
        $this->making[] = $class;

        return $this->made[$class] = ($this->make)($this->callable($class))->resolve($this);
    }

    /** @param class-string $class */
    private function object(string $class): object
    {
        if (isset($this->objects[$class])) {
            return $this->objects[$class];
        }
        $object = ($this->resolver)($class);
        if (!$object instanceof $class) {
            throw new \InvalidArgumentException(
                sprintf('resolve: the resolver gives %s for %s', get_debug_type($object), $class),
            );
        }

        return $this->objects[$class] = $object;
    }
}
