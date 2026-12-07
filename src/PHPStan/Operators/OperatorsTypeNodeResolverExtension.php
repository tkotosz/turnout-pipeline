<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\Operators;

use PHPStan\Analyser\NameScope;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeNodeResolverAwareExtension;
use PHPStan\PhpDoc\TypeNodeResolverExtension;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Type\Type;

/** `Exclude<T, U>`, `TemplateTypes<T, Class, 'Name'>` and `IntersectionOf<T>` in PHPDoc. */
final class OperatorsTypeNodeResolverExtension implements TypeNodeResolverExtension, TypeNodeResolverAwareExtension
{
    private TypeNodeResolver $resolver;

    public function setTypeNodeResolver(TypeNodeResolver $typeNodeResolver): void
    {
        $this->resolver = $typeNodeResolver;
    }

    public function resolve(TypeNode $typeNode, NameScope $nameScope): ?Type
    {
        if (!$typeNode instanceof GenericTypeNode) {
            return null;
        }
        $arguments = $typeNode->genericTypes;
        $operator = (string) $typeNode->type;
        if ($operator === 'Exclude' && \count($arguments) === 2) {
            return new ExcludeType($this->resolver->resolve($arguments[0], $nameScope), $this->resolver->resolve($arguments[1], $nameScope));
        }
        if ($operator === 'IntersectionOf' && \count($arguments) === 1) {
            return new IntersectionOfType($this->resolver->resolve($arguments[0], $nameScope));
        }
        if ($operator === 'TemplateTypes' && \count($arguments) === 3) {
            // the class, and the template's name as a string literal: as template-type<…> takes them
            $class = $this->resolver->resolve($arguments[1], $nameScope)->getObjectClassNames()[0] ?? null;
            $name = $this->resolver->resolve($arguments[2], $nameScope)->getConstantStrings()[0] ?? null;
            if ($class === null || $name === null) {
                return null;
            }
            /** @var class-string $class an object type's class */

            return new TemplateTypesType($this->resolver->resolve($arguments[0], $nameScope), $class, $name->getValue());
        }

        return null;
    }
}
