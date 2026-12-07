<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\Operators;

use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Type\CompoundType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\Traits\LateResolvableTypeTrait;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;

/**
 * IntersectionOf<T>: the values of the array T, all at once (`array{a: Request, b: HasId}` →
 * `Request&HasId`, that is `Request`): what `value-of<T>` gives as a union, as an intersection.
 * Taken value by value, so a value that is a subtype of another is not lost (a union of the two
 * would be the wider one).
 */
// @phpstan-ignore phpstanApi.interface (as PHPStan's guide to late-resolvable types shows: may need a change in a minor PHPStan version)
final class IntersectionOfType implements CompoundType, LateResolvableType
{
    use LateResolvableTypeTrait;

    public function __construct(private Type $array)
    {
    }

    public function getReferencedClasses(): array
    {
        return $this->array->getReferencedClasses();
    }

    public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
    {
        return $this->array->getReferencedTemplateTypes($positionVariance);
    }

    public function equals(Type $type): bool
    {
        return $type instanceof self && $this->array->equals($type->array);
    }

    public function describe(VerbosityLevel $level): string
    {
        return \sprintf('IntersectionOf<%s>', $this->array->describe($level));
    }

    public function isResolvable(): bool
    {
        return !TypeUtils::containsTemplateType($this->array);
    }

    protected function getResult(): Type
    {
        $array = TypeUtils::resolveLateResolvableTypes($this->array);
        $shapes = $array->getConstantArrays();
        if ($shapes !== []) {
            return TypeCombinator::union(...array_map(
                static fn ($shape): Type => TypeCombinator::intersect(...array_map(TypeUtils::resolveLateResolvableTypes(...), $shape->getValueTypes())),
                $shapes,
            ));
        }
        // an array of unknown keys: every value is of its one value type
        return $array->isArray()->yes() ? $array->getIterableValueType() : new ErrorType();
    }

    /** @param callable(Type): Type $cb */
    public function traverse(callable $cb): Type
    {
        $array = $cb($this->array);

        return $array === $this->array ? $this : new self($array);
    }

    public function traverseSimultaneously(Type $right, callable $cb): Type
    {
        if (!$right instanceof self) {
            return $this;
        }
        $array = $cb($this->array, $right->array);

        return $array === $this->array ? $this : new self($array);
    }

    public function generalize(GeneralizePrecision $precision): Type
    {
        return $this;
    }

    public function toPhpDocNode(): TypeNode
    {
        return new GenericTypeNode(new IdentifierTypeNode('IntersectionOf'), [$this->array->toPhpDocNode()]);
    }
}
