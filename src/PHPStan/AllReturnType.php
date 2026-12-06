<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Pipeline\AllParts;
use Pipeline\Construct;
use Pipeline\ValidateAllParts;

/**
 * The type of `Construct::all($a, $b, …)` and `Construct::validateAll($a, $b, …)`: what the parts
 * take, the values they give in order (a list shape, `array{User, Orders}`), and every error any
 * of them can end with.
 */
final class AllReturnType implements DynamicStaticMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return Construct::class;
    }

    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return in_array($methodReflection->getName(), ['all', 'validateAll'], true);
    }

    public function getTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
    {
        $inputs = [];
        $values = ConstantArrayTypeBuilder::createEmpty();
        $errors = [];
        foreach ($methodCall->getArgs() as $arg) {
            $types = Pipelines::types($scope->getType($arg->value));
            if ($types === null || $arg->unpack) {
                return null;
            }
            $inputs[] = $types[0];
            $values->setOffsetValueType(null, $types[1]);
            $errors[] = $types[2];
        }
        if ($inputs === []) {
            return null;
        }

        return new GenericObjectType($methodReflection->getName() === 'all' ? AllParts::class : ValidateAllParts::class, [
            TypeCombinator::intersect(...$inputs),
            $values->getArray(),
            TypeCombinator::union(...$errors),
        ]);
    }
}
