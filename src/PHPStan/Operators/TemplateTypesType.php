<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\Operators;

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Type\ArrayType;
use PHPStan\Type\CompoundType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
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
 * TemplateTypes<T, Class, 'Name'>: the array T with each value replaced by its template type
 * Name of Class, the keys kept: `array{user: Pipeline<Request, User, E>}` → `array{user: User}`.
 * What `template-type<…>` does for one type, for every value of an array.
 */
// @phpstan-ignore phpstanApi.interface (as PHPStan's guide to late-resolvable types shows: may need a change in a minor PHPStan version)
final class TemplateTypesType implements CompoundType, LateResolvableType
{
    use LateResolvableTypeTrait;

    /** @param class-string $class */
    public function __construct(private Type $array, private string $class, private string $name)
    {
    }

    public function getReferencedClasses(): array
    {
        return [...$this->array->getReferencedClasses(), $this->class];
    }

    public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
    {
        return $this->array->getReferencedTemplateTypes($positionVariance);
    }

    public function equals(Type $type): bool
    {
        return $type instanceof self && $this->array->equals($type->array) && $this->class === $type->class && $this->name === $type->name;
    }

    public function describe(VerbosityLevel $level): string
    {
        return \sprintf("TemplateTypes<%s, %s, '%s'>", $this->array->describe($level), $this->class, $this->name);
    }

    public function isResolvable(): bool
    {
        return !TypeUtils::containsTemplateType($this->array);
    }

    protected function getResult(): Type
    {
        $of = fn (Type $value): Type => $value->getTemplateType($this->class, $this->name);
        $array = TypeUtils::resolveLateResolvableTypes($this->array);
        $shapes = $array->getConstantArrays();
        if ($shapes !== []) {
            $results = [];
            foreach ($shapes as $shape) {
                $builder = ConstantArrayTypeBuilder::createEmpty();
                foreach ($shape->getKeyTypes() as $i => $key) {
                    $builder->setOffsetValueType($key, $of($shape->getValueTypes()[$i]), $shape->isOptionalKey($i));
                }
                $results[] = $builder->getArray();
            }

            return TypeCombinator::union(...$results);
        }
        if ($array->isArray()->yes()) {
            return new ArrayType($array->getIterableKeyType(), $of($array->getIterableValueType()));
        }

        return new ErrorType();
    }

    /** @param callable(Type): Type $cb */
    public function traverse(callable $cb): Type
    {
        $array = $cb($this->array);

        return $array === $this->array ? $this : new self($array, $this->class, $this->name);
    }

    public function traverseSimultaneously(Type $right, callable $cb): Type
    {
        if (!$right instanceof self) {
            return $this;
        }
        $array = $cb($this->array, $right->array);

        return $array === $this->array ? $this : new self($array, $this->class, $this->name);
    }

    public function generalize(GeneralizePrecision $precision): Type
    {
        return $this;
    }

    public function toPhpDocNode(): TypeNode
    {
        return new GenericTypeNode(new IdentifierTypeNode('TemplateTypes'), [
            $this->array->toPhpDocNode(),
            new IdentifierTypeNode($this->class),
            new ConstTypeNode(new ConstExprStringNode($this->name, ConstExprStringNode::SINGLE_QUOTED)),
        ]);
    }
}
