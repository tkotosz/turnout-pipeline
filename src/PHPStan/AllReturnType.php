<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Pipeline\BrokenPipe;
use Pipeline\Construct;
use Pipeline\Invalid;
use Pipeline\Pipeline;

/**
 * The type of `Construct::all(user: $a, orders: $b)` and `Construct::validateAll(…)`: a pipeline
 * taking what the parts take, giving their values by name (`array{user: User, orders: Orders}`),
 * with every error any of them can end with; for `validateAll`, the domain errors together in
 * one Invalid, a BrokenPipe beside it. Parts not named: the types written on the methods (and
 * AllNamedRule reports them).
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
            // PHPStan hands extensions the arguments by position; the name is on the one written
            $written = $arg->getAttribute(ArgumentsNormalizer::ORIGINAL_ARG_ATTRIBUTE);
            $name = $written instanceof Arg ? $written->name : $arg->name;
            $types = Pipelines::types($scope->getType($arg->value));
            if ($types === null || $arg->unpack || $name === null) {
                return null;
            }
            $inputs[] = $types[0];
            $values->setOffsetValueType(new ConstantStringType($name->toString()), $types[1]);
            $errors[] = $types[2];
        }
        if ($inputs === []) {
            return null;
        }
        $errors = TypeCombinator::union(...$errors);
        if ($methodReflection->getName() === 'validateAll') {
            // the domain errors together as one Invalid (none when no part can give one); a
            // BrokenPipe of a part stays as it is
            $brokenPipe = new ObjectType(BrokenPipe::class);
            $problems = TypeCombinator::remove($errors, $brokenPipe);
            $errors = TypeCombinator::union(
                $problems instanceof NeverType ? new NeverType() : new GenericObjectType(Invalid::class, [$problems]),
                TypeCombinator::intersect($errors, $brokenPipe),
            );
        }

        return new GenericObjectType(Pipeline::class, [
            TypeCombinator::intersect(...$inputs),
            $values->getArray(),
            Pipelines::errors($errors),
        ]);
    }
}
