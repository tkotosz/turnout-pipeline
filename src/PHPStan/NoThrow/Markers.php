<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\NoThrow;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\AttributeReflection;
use PHPStan\Reflection\ClassReflection;

/**
 * @internal What declares that code throws nothing: `@throws void`, or one of the attributes the
 * configuration lists (`pipeline.noThrow.attributes`). Each answer is the marker found, as people
 * read it (`#[NoThrow]`, `@throws void`), or null.
 */
final readonly class Markers
{
    /** @param list<string> $attributes the attribute classes that mean "throws nothing" */
    public function __construct(private array $attributes)
    {
    }

    /** The markers, as a reminder in a message: `#[NoThrow] or @throws void`. */
    public function listed(): string
    {
        return implode(' or ', [...array_map(self::shown(...), $this->attributes), '@throws void']);
    }

    /**
     * On code as written: a closure, an arrow function, a function, a method.
     *
     * @param array<Node\AttributeGroup> $groups
     */
    public function onNode(array $groups, ?string $doc): ?string
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                if (in_array($attribute->name->toString(), $this->attributes, true)) {
                    return self::shown($attribute->name->toString());
                }
            }
        }

        // the tag at the start of a PHPDoc line (after `/**` or `*`), not a mention of it in prose
        return $doc !== null && preg_match('~(?:^|\n)\s*(?:/\*\*|\*)\s*@throws\s+void\b~', $doc) === 1 ? '@throws void' : null;
    }

    /** On a closure or an arrow function as written: its attributes, and its PHPDoc wherever it was put. */
    public function onClosure(Expr\Closure|Expr\ArrowFunction $closure, Scope $scope): ?string
    {
        return $this->onNode($closure->attrGroups, self::docBefore($closure, $scope));
    }

    /** On a class's `__invoke` (or the class), as reflection sees it. */
    public function onInvokable(ClassReflection $class): ?string
    {
        if (!$class->hasNativeMethod('__invoke')) {
            return null;
        }
        $invoke = $class->getNativeMethod('__invoke');
        $found = $this->inAttributes([...$class->getAttributes(), ...$invoke->getAttributes()]);
        if ($found !== null) {
            return $found;
        }

        return $invoke->getThrowType()?->isVoid()->yes() === true ? '@throws void' : null;
    }

    /** @param list<AttributeReflection> $attributes */
    public function inAttributes(array $attributes): ?string
    {
        foreach ($attributes as $attribute) {
            if (in_array($attribute->getName(), $this->attributes, true)) {
                return self::shown($attribute->getName());
            }
        }

        return null;
    }

    /**
     * A closure's PHPDoc: its own, or (written inside an argument list, where the parser gives it to
     * the argument) the doc comment just before it in the file.
     */
    private static function docBefore(Expr\Closure|Expr\ArrowFunction $closure, Scope $scope): ?string
    {
        $own = $closure->getDocComment();
        if ($own !== null) {
            return $own->getText();
        }
        $source = @file_get_contents($scope->getFile());
        $start = $closure->getStartFilePos();
        if ($source === false || $start < 0) {
            return null;
        }
        $before = rtrim(substr($source, 0, $start));

        return str_ends_with($before, '*/') && preg_match('~/\*\*(?:(?!\*/).)*\*/$~s', $before, $match) === 1 ? $match[0] : null;
    }

    private static function shown(string $attribute): string
    {
        $at = strrpos($attribute, '\\');

        return '#[' . ($at === false ? $attribute : substr($attribute, $at + 1)) . ']';
    }
}
