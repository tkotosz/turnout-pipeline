<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\NoThrow;

use PHPStan\Analyser\NameScope;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeNodeResolverAwareExtension;
use PHPStan\PhpDoc\TypeNodeResolverExtension;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Type\Type;

/** @internal `DeclaredThrows<'param', T>` in PHPDoc. */
final class DeclaredThrowsTypeNodeResolverExtension implements TypeNodeResolverExtension, TypeNodeResolverAwareExtension
{
    private TypeNodeResolver $resolver;

    public function setTypeNodeResolver(TypeNodeResolver $typeNodeResolver): void
    {
        $this->resolver = $typeNodeResolver;
    }

    public function resolve(TypeNode $typeNode, NameScope $nameScope): ?Type
    {
        if (!$typeNode instanceof GenericTypeNode || (string) $typeNode->type !== 'DeclaredThrows' || \count($typeNode->genericTypes) !== 2) {
            return null;
        }
        $parameter = $this->resolver->resolve($typeNode->genericTypes[0], $nameScope)->getConstantStrings()[0] ?? null;

        return $parameter === null ? null : new DeclaredThrowsType($parameter->getValue(), $this->resolver->resolve($typeNode->genericTypes[1], $nameScope));
    }
}
