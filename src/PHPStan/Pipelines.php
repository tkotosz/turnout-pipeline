<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use Pipeline\Pipeline;

/** @internal Reading a pipeline's types (TIn, TOut, TErr) from a PHPStan type. */
final class Pipelines
{
    /**
     * A pipeline's error type as worked out: no error left is an explicit `never` (a union with
     * everything removed is an implicit one, which templates cannot be resolved from: such a
     * pipeline could not be given to `each()` or the like).
     */
    public static function errors(Type $errors): Type
    {
        return $errors instanceof NeverType && !$errors->isExplicit() ? new NeverType(true) : $errors;
    }

    /** @return array{Type, Type, Type}|null its input, value and error types; null when it is not a pipeline */
    public static function types(Type $type): ?array
    {
        if (!new ObjectType(Pipeline::class)->isSuperTypeOf($type)->yes()) {
            return null;
        }

        return [
            $type->getTemplateType(Pipeline::class, 'TIn'),
            $type->getTemplateType(Pipeline::class, 'TOut'),
            $type->getTemplateType(Pipeline::class, 'TErr'),
        ];
    }
}
