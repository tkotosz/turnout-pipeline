<?php

declare(strict_types=1);

namespace Turnout;

use Turnout\Internal\AllStage;
use Turnout\Internal\ChooseStage;
use Turnout\Internal\EachStage;
use Turnout\Internal\ValidateAllStage;
use Turnout\Internal\ValidateEachStage;
use Turnout\Types\Type;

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
        return Pipeline::ofStage('choose', $choices[array_key_first($choices)]->inputType(), $stage);
    }

    /**
     * A pipeline over every item of an iterable (an array with any keys, a collection, a
     * generator): the list of their values in the order the items came, or the error of the first
     * item that ends with one.
     *
     * @template TIn
     * @template TOut
     * @template TErr of DomainError
     * @param Pipeline<TIn, TOut, TErr> $each
     * @return Pipeline<iterable<TIn>, list<TOut>, TErr>
     */
    public static function each(Pipeline $each): Pipeline
    {
        $stage = new EachStage($each);

        /** @var Pipeline<iterable<TIn>, list<TOut>, TErr> */
        return Pipeline::ofStage('each ' . $each->describe()->name, Type::iterableOf($each->inputType()), $stage);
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
    public static function all(array $parts): Pipeline
    {
        $parts = self::named('all', $parts);
        $stage = new AllStage($parts);

        /** @var Pipeline<IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>, TemplateTypes<TParts, Pipeline, 'TOut'>, template-type<value-of<TParts>, Pipeline, 'TErr'>> */
        return Pipeline::ofStage('all', $parts[array_key_first($parts)]->inputType(), $stage);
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
    public static function validateAll(array $parts): Pipeline
    {
        $parts = self::named('validateAll', $parts);
        $stage = new ValidateAllStage($parts);

        /** @var Pipeline<IntersectionOf<TemplateTypes<TParts, Pipeline, 'TIn'>>, TemplateTypes<TParts, Pipeline, 'TOut'>, (template-type<value-of<TParts>, Pipeline, 'TErr'> is BrokenPipe ? never : Invalid<Exclude<template-type<value-of<TParts>, Pipeline, 'TErr'>, BrokenPipe>>)|(BrokenPipe&template-type<value-of<TParts>, Pipeline, 'TErr'>)> */
        return Pipeline::ofStage('validate all', $parts[array_key_first($parts)]->inputType(), $stage);
    }

    /**
     * Like `each()`, but every item runs whatever fails: the list of their values, or an Invalid
     * holding every item's error by the item's position (0, 1, 2, … in the order they came). A BrokenPipe is given as it is.
     *
     * @template TIn
     * @template TOut
     * @template TErr of DomainError
     * @param Pipeline<TIn, TOut, TErr> $each
     * @return Pipeline<iterable<TIn>, list<TOut>, Invalid<(TErr is BrokenPipe ? never : TErr)>|BrokenPipe>
     */
    public static function validateEach(Pipeline $each): Pipeline
    {
        $stage = new ValidateEachStage($each);

        /** @var Pipeline<iterable<TIn>, list<TOut>, Invalid<(TErr is BrokenPipe ? never : TErr)>|BrokenPipe> */
        return Pipeline::ofStage('validate each ' . $each->describe()->name, Type::iterableOf($each->inputType()), $stage);
    }

    /**
     * The parts, every one named (PHPStan checks it; this, for code it does not see).
     *
     * @param array<mixed> $parts
     * @return non-empty-array<string, Pipeline<mixed, mixed, DomainError>>
     */
    private static function named(string $construct, array $parts): array
    {
        $named = [];
        foreach ($parts as $name => $part) {
            if (!is_string($name) || !$part instanceof Pipeline) {
                throw new \InvalidArgumentException("$construct: give the parts by name, as in $construct(['user' => \$findUser, 'orders' => \$findOrders])");
            }
            /** @var Pipeline<mixed, mixed, DomainError> $part */
            $named[$name] = $part;
        }
        if ($named === []) {
            throw new \InvalidArgumentException("$construct: give at least one part");
        }

        return $named;
    }
}
