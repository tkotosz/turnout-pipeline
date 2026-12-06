<?php

declare(strict_types=1);

namespace Pipeline;

use Pipeline\Internal\AllStage;
use Pipeline\Internal\ChooseStage;
use Pipeline\Internal\EachStage;

/**
 * The few ways a flow leaves a straight line. Each gives a pipeline, so it is a step itself and
 * constructs nest.
 */
final class Construct
{
    /**
     * The first pipeline that takes the input: one whose guard step does not give NotAccepted.
     * When none does, NoneAccepted.
     *
     * @template TIn
     * @template TOut
     * @template TErr of DomainError
     * @param Pipeline<TIn, TOut, TErr> ...$choices
     * @return Pipeline<TIn, TOut, (TErr is NotAccepted ? never : TErr)|NoneAccepted>
     */
    public static function choose(Pipeline ...$choices): Pipeline
    {
        if ($choices === []) {
            throw new \InvalidArgumentException('choose: give at least one pipeline');
        }
        $stage = new ChooseStage(array_values($choices));

        /** @var Pipeline<TIn, TOut, (TErr is NotAccepted ? never : TErr)|NoneAccepted> */
        return Pipeline::ofStage('choose', $stage->describe()->input, $stage);
    }

    /**
     * A pipeline over every item of a list: the list of their values, or the error of the first
     * item that ends with one.
     *
     * @template TIn
     * @template TOut
     * @template TErr of DomainError
     * @param Pipeline<TIn, TOut, TErr> $each
     * @return Pipeline<list<TIn>, list<TOut>, TErr>
     */
    public static function each(Pipeline $each): Pipeline
    {
        $stage = new EachStage($each);

        /** @var Pipeline<list<TIn>, list<TOut>, TErr> */
        return Pipeline::ofStage('each ' . $each->describe()->name, $stage->describe()->input, $stage);
    }

    /**
     * Several pipelines on the same input, each named after a constructor parameter of `$into`:
     * their values make the object, or the error of the first part that ends with one is given.
     * Typed by the PHPStan extension; the parts are checked against the constructor.
     *
     * @template T of object
     * @param class-string<T> $into
     * @param Pipeline<mixed, mixed, DomainError> ...$parts named after the constructor's parameters
     * @return Pipeline<mixed, T, DomainError>
     */
    public static function all(string $into, Pipeline ...$parts): Pipeline
    {
        $named = [];
        foreach ($parts as $name => $part) {
            if (!is_string($name)) {
                throw new \InvalidArgumentException('all: name every part after a constructor parameter of ' . $into);
            }
            $named[$name] = $part;
        }
        $stage = new AllStage($into, $named);

        /** @var Pipeline<mixed, T, DomainError> */
        return Pipeline::ofStage('all into ' . substr($into, (int) strrpos("\\$into", '\\')), $stage->describe()->input, $stage);
    }
}
