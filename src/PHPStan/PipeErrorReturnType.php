<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Pipeline\BrokenPipe;
use Pipeline\DomainError;
use Pipeline\Pipeline;

/**
 * The type of `$pipeline->pipeError($handler)`: the errors the handler takes are gone; what it
 * returns joins the value track (values) or stays on the error track (domain errors). PHPDoc
 * cannot say this: it would need a condition between the pipeline's error type and the
 * handler's, which PHPStan does not resolve.
 */
final class PipeErrorReturnType implements DynamicMethodReturnTypeExtension
{
    public function getClass(): string
    {
        return Pipeline::class;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'pipeError';
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        $types = Pipelines::types($scope->getType($methodCall->var));
        $handler = $methodCall->getArgs()[0] ?? null;
        if ($types === null || $handler === null) {
            return null;
        }
        [$in, $out, $errors] = $types;
        $acceptor = $scope->getType($handler->value)->getCallableParametersAcceptors($scope)[0] ?? null;
        $handled = $acceptor?->getParameters()[0]?->getType();
        if ($acceptor === null || $handled === null) {
            return null;
        }
        $domainError = new ObjectType(DomainError::class);
        $returned = $acceptor->getReturnType();

        // the handler's exception becomes a BrokenPipe, unless it is marked NoThrow (or a pipeline,
        // whose own errors already say)
        $own = Marked::throwsNothingOfItsOwn($handler->value, $scope) ? [] : [new ObjectType(BrokenPipe::class)];

        return new GenericObjectType(Pipeline::class, [
            $in,
            TypeCombinator::union($out, TypeCombinator::remove($returned, $domainError)),
            Pipelines::errors(TypeCombinator::union(TypeCombinator::remove($errors, $handled), TypeCombinator::intersect($returned, $domainError), ...$own)),
        ]);
    }
}
