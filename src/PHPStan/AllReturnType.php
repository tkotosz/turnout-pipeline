<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Pipeline\Construct;
use Pipeline\Pipeline;

/**
 * The type of `Construct::all(Into::class, name: $pipeline, …)`: what the parts take, the class
 * their values are joined into, and every error any part can end with.
 */
final class AllReturnType implements DynamicStaticMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return Construct::class;
    }

    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'all';
    }

    public function getTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
    {
        $args = $methodCall->getArgs();
        $into = $args[0] ?? null;
        if ($into === null) {
            return null;
        }
        $inputs = [];
        $errors = [];
        foreach (array_slice($args, 1) as $arg) {
            $types = Pipelines::types($scope->getType($arg->value));
            if ($types === null) {
                return null;
            }
            $inputs[] = $types[0];
            $errors[] = $types[2];
        }

        return new GenericObjectType(Pipeline::class, [
            $inputs === [] ? new NeverType() : TypeCombinator::intersect(...$inputs),
            $scope->getType($into->value)->getClassStringObjectType(),
            $errors === [] ? new NeverType() : TypeCombinator::union(...$errors),
        ]);
    }
}
