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
use Pipeline\Invalid;
use Pipeline\Pipeline;

/**
 * The type of `Construct::all(…)->into($combine)`: a pipeline taking what the parts take, giving
 * what the function returns (split into the value and domain errors, as for a step), with the
 * parts' errors and a BrokenPipe. For `validateAll(…)->into()` (`collects`), the parts' errors come
 * together in one Invalid, the BrokenPipe beside it.
 */
final readonly class IntoReturnType implements DynamicMethodReturnTypeExtension
{
    /** @param class-string $parts AllParts or ValidateAllParts */
    public function __construct(private string $parts, private bool $collects)
    {
    }

    public function getClass(): string
    {
        return $this->parts;
    }

    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'into';
    }

    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        $parts = $scope->getType($methodCall->var);
        $combine = $methodCall->getArgs()[0] ?? null;
        if (!new ObjectType($this->parts)->isSuperTypeOf($parts)->yes() || $combine === null) {
            return null;
        }
        $acceptor = $scope->getType($combine->value)->getCallableParametersAcceptors($scope)[0] ?? null;
        if ($acceptor === null) {
            return null;
        }
        $returned = $acceptor->getReturnType();
        $domainError = new ObjectType(DomainError::class);

        $brokenPipe = new ObjectType(BrokenPipe::class);
        $errors = $parts->getTemplateType($this->parts, 'TErr');
        if ($this->collects) {
            // the domain errors together as one Invalid; a BrokenPipe of a part stays as it is
            $errors = TypeCombinator::union(
                new GenericObjectType(Invalid::class, [TypeCombinator::remove($errors, $brokenPipe)]),
                TypeCombinator::intersect($errors, $brokenPipe),
            );
        }
        // the combining function's exception: a BrokenPipe, unless it is marked NoThrow
        $own = Marked::throwsNothingOfItsOwn($combine->value, $scope) ? [] : [$brokenPipe];

        return new GenericObjectType(Pipeline::class, [
            $parts->getTemplateType($this->parts, 'TIn'),
            TypeCombinator::remove($returned, $domainError),
            Pipelines::errors(TypeCombinator::union($errors, TypeCombinator::intersect($returned, $domainError), ...$own)),
        ]);
    }
}
