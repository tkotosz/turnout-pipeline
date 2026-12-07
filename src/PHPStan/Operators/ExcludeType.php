<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\Operators;

use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Type\CompoundType;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\LateResolvableType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Traits\LateResolvableTypeTrait;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;

/**
 * Exclude<T, U>: the members of the union T that are not U (a subtype of U is removed too; a
 * member only partly U is kept). Resolved once T and U hold no template types any more.
 */
// @phpstan-ignore phpstanApi.interface (as PHPStan's guide to late-resolvable types shows: may need a change in a minor PHPStan version)
final class ExcludeType implements CompoundType, LateResolvableType
{
    use LateResolvableTypeTrait;

    public function __construct(private Type $from, private Type $removed)
    {
    }

    public function getReferencedClasses(): array
    {
        return [...$this->from->getReferencedClasses(), ...$this->removed->getReferencedClasses()];
    }

    public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
    {
        return [...$this->from->getReferencedTemplateTypes($positionVariance), ...$this->removed->getReferencedTemplateTypes($positionVariance)];
    }

    public function equals(Type $type): bool
    {
        return $type instanceof self && $this->from->equals($type->from) && $this->removed->equals($type->removed);
    }

    public function describe(VerbosityLevel $level): string
    {
        return \sprintf('Exclude<%s, %s>', $this->from->describe($level), $this->removed->describe($level));
    }

    public function isResolvable(): bool
    {
        return !TypeUtils::containsTemplateType($this->from) && !TypeUtils::containsTemplateType($this->removed);
    }

    protected function getResult(): Type
    {
        // late types inside (a template-type<…> of a union, say) resolved first, so the union is seen
        $from = TypeUtils::resolveLateResolvableTypes($this->from);
        $removed = TypeUtils::resolveLateResolvableTypes($this->removed);
        $kept = [];
        foreach (TypeUtils::flattenTypes($from) as $member) {
            if (!$removed->isSuperTypeOf($member)->yes()) {
                $kept[] = $member;
            }
        }

        // nothing left: an explicit never (an empty union is an implicit one, which PHPStan takes
        // for a type it could not work out)
        return $kept === [] ? new NeverType(true) : TypeCombinator::union(...$kept);
    }

    /** @param callable(Type): Type $cb */
    public function traverse(callable $cb): Type
    {
        $from = $cb($this->from);
        $removed = $cb($this->removed);

        return $from === $this->from && $removed === $this->removed ? $this : new self($from, $removed);
    }

    public function traverseSimultaneously(Type $right, callable $cb): Type
    {
        if (!$right instanceof self) {
            return $this;
        }
        $from = $cb($this->from, $right->from);
        $removed = $cb($this->removed, $right->removed);

        return $from === $this->from && $removed === $this->removed ? $this : new self($from, $removed);
    }

    public function generalize(\PHPStan\Type\GeneralizePrecision $precision): Type
    {
        return $this;
    }

    public function toPhpDocNode(): TypeNode
    {
        return new GenericTypeNode(new IdentifierTypeNode('Exclude'), [$this->from->toPhpDocNode(), $this->removed->toPhpDocNode()]);
    }
}
