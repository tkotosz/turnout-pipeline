<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\NoThrow;

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Type\CompoundType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Traits\LateResolvableTypeTrait;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

/**
 * @internal DeclaredThrows<'param', T>: T, unless the callable given for the parameter `param`
 * declares it throws nothing (a configured attribute, or `@throws void`): then never. Filled in at
 * the call, from the argument as written (CallSiteDeclaredThrows); not filled in, T.
 */
// @phpstan-ignore phpstanApi.interface (as PHPStan's guide to late-resolvable types shows: may need a change in a minor PHPStan version)
final class DeclaredThrowsType implements CompoundType, LateResolvableType
{
    use LateResolvableTypeTrait;

    public function __construct(public readonly string $parameter, public readonly Type $given)
    {
    }

    public function answer(bool $promised): Type
    {
        return $promised ? new NeverType(true) : $this->given;
    }

    public function getReferencedClasses(): array
    {
        return $this->given->getReferencedClasses();
    }

    public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
    {
        return $this->given->getReferencedTemplateTypes($positionVariance);
    }

    public function equals(Type $type): bool
    {
        return $type instanceof self && $type->parameter === $this->parameter && $this->given->equals($type->given);
    }

    public function describe(VerbosityLevel $level): string
    {
        return \sprintf("DeclaredThrows<'%s', %s>", $this->parameter, $this->given->describe($level));
    }

    public function isResolvable(): bool
    {
        // only the call knows its arguments
        return false;
    }

    protected function getResult(): Type
    {
        return $this->given;
    }

    /** @param callable(Type): Type $cb */
    public function traverse(callable $cb): Type
    {
        $given = $cb($this->given);

        return $given === $this->given ? $this : new self($this->parameter, $given);
    }

    public function traverseSimultaneously(Type $right, callable $cb): Type
    {
        if (!$right instanceof self) {
            return $this;
        }
        $given = $cb($this->given, $right->given);

        return $given === $this->given ? $this : new self($this->parameter, $given);
    }

    public function generalize(GeneralizePrecision $precision): Type
    {
        return $this;
    }

    public function toPhpDocNode(): TypeNode
    {
        return new GenericTypeNode(new IdentifierTypeNode('DeclaredThrows'), [
            new ConstTypeNode(new ConstExprStringNode($this->parameter, ConstExprStringNode::SINGLE_QUOTED)),
            $this->given->toPhpDocNode(),
        ]);
    }
}
