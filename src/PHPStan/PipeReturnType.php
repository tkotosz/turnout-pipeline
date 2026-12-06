<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Pipeline\DomainError;
use Pipeline\Pipeline;

/**
 * `pipe()` and `tee()` with a callable that throws nothing of its own (marked NoThrow, or a
 * pipeline): the errors grow by the domain errors it returns, without the BrokenPipe its
 * exception would otherwise become. Other callables: the types written on the methods.
 */
final class PipeReturnType implements DynamicMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return Pipeline::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return in_array($methodReflection->getName(), ['pipe', 'tee'], true);
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        $callable = $methodCall->getArgs()[0]->value ?? null;
        $before = Pipelines::types($scope->getType($methodCall->var));
        if ($callable === null || $before === null || !Marked::throwsNothingOfItsOwn($callable, $scope)) {
            return null;
        }
        $written = Pipelines::types(ParametersAcceptorSelector::selectFromArgs($scope, $methodCall->getArgs(), $methodReflection->getVariants())->getReturnType());
        $acceptor = $scope->getType($callable)->getCallableParametersAcceptors($scope)[0] ?? null;
        if ($written === null || $acceptor === null) {
            return null;
        }
        [$in, , $errors] = $before;

        return new GenericObjectType(Pipeline::class, [
            $in,
            $written[1],
            Pipelines::errors(TypeCombinator::union($errors, TypeCombinator::intersect($acceptor->getReturnType(), new ObjectType(DomainError::class)))),
        ]);
    }
}
