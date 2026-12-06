<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use Pipeline\NoThrow;
use Pipeline\Pipeline;

/** Whether a callable given to a pipeline adds no BrokenPipe of its own. */
final class Marked
{
    /**
     * A closure or arrow function marked NoThrow, an object whose class or __invoke is, or a
     * pipeline (its steps' exceptions are already in its errors; nothing of its own).
     */
    public static function throwsNothingOfItsOwn(Expr $callable, Scope $scope): bool
    {
        if ($callable instanceof Expr\Closure || $callable instanceof Expr\ArrowFunction) {
            return self::inGroups($callable->attrGroups);
        }
        $classes = $scope->getType($callable)->getObjectClassReflections();
        if ($classes === []) {
            return false;
        }
        foreach ($classes as $class) {
            if ($class->is(Pipeline::class)) {
                continue;
            }
            $native = $class->getNativeReflection();
            $marked = $native->getAttributes(NoThrow::class) !== []
                || ($native->hasMethod('__invoke') && $native->getMethod('__invoke')->getAttributes(NoThrow::class) !== []);
            if (!$marked) {
                return false;
            }
        }

        return true;
    }

    /** @param array<AttributeGroup> $groups */
    public static function inGroups(array $groups): bool
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($attribute->name->toString() === NoThrow::class) {
                    return true;
                }
            }
        }

        return false;
    }
}
