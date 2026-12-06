<?php

declare(strict_types=1);

namespace Pipeline;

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
     * Several pipelines on the same input, run in order: their values are combined by the
     * function given to `into()`, one parameter per part (applicative, as `liftA2` or `mapN`). The
     * first part that ends with an error gives that error. Typed by the PHPStan extension.
     *
     * @param Pipeline<mixed, mixed, DomainError> ...$parts
     * @return AllParts<mixed, list<mixed>, DomainError>
     */
    public static function all(Pipeline ...$parts): AllParts
    {
        if ($parts === [] || !array_is_list($parts)) {
            throw new \InvalidArgumentException('all: give the parts in order, at least one');
        }

        return new AllParts($parts);
    }
}
