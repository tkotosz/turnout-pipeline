<?php

declare(strict_types=1);

namespace Turnout\Internal;

use Turnout\NoThrow;

/** @internal What a step or handler is, read by reflection: its name and its types as written. */
final class Callables
{
    public static function reflect(callable $callable): \ReflectionFunction
    {
        return new \ReflectionFunction(\Closure::fromCallable($callable));
    }

    /** Its class (an invokable object), its function, or a closure with where it is written. */
    public static function label(callable $callable): string
    {
        if (is_object($callable) && !$callable instanceof \Closure) {
            return $callable::class;
        }
        $function = self::reflect($callable);
        if (!$function->isClosure() || !str_starts_with($function->getName(), '{closure')) {
            $class = $function->getClosureScopeClass();

            return ($class === null ? '' : $class->getName() . '::') . $function->getName();
        }

        return sprintf('closure at %s:%d', basename((string) $function->getFileName()), (int) $function->getStartLine());
    }

    /** Whether it is marked NoThrow: on its class or its __invoke (an invokable object), or itself. */
    public static function noThrow(callable $callable): bool
    {
        if (is_object($callable) && !$callable instanceof \Closure) {
            $class = new \ReflectionClass($callable);
            $invoke = $class->hasMethod('__invoke') ? $class->getMethod('__invoke') : null;

            return $class->getAttributes(NoThrow::class) !== []
                || ($invoke !== null && ($invoke->getAttributes(NoThrow::class) !== [] || self::throwsVoid($invoke)));
        }
        $function = self::reflect($callable);

        return $function->getAttributes(NoThrow::class) !== [] || self::throwsVoid($function);
    }

    /** `@throws void` in its PHPDoc: it declares it throws nothing (as PHPStan reads it). */
    private static function throwsVoid(\ReflectionFunctionAbstract $function): bool
    {
        // the tag at the start of a PHPDoc line (after `/**` or `*`), not a mention of it in prose
        return preg_match('~(?:^|\n)\s*(?:/\*\*|\*)\s*@throws\s+void\b~', (string) $function->getDocComment()) === 1;
    }

    /** Its parameter's type: as written in PHPDoc (`@param list<User> $users`) when there, refining the native one. */
    public static function input(callable $callable): string
    {
        $function = self::declared($callable);
        $parameter = $function->getParameters()[0] ?? null;
        $native = (string) $parameter?->getType() ?: 'mixed';
        $doc = $parameter === null ? null : self::docType((string) $function->getDocComment(), 'param', $parameter->getName());

        return $doc === null ? $native : self::refined($native, $doc);
    }

    /** Its return type: as written in PHPDoc (`@return list<User>`) when there, refining the native one. */
    public static function output(callable $callable): string
    {
        $function = self::declared($callable);
        $native = (string) $function->getReturnType() ?: 'mixed';
        $doc = self::docType((string) $function->getDocComment(), 'return');

        return $doc === null ? $native : self::refined($native, $doc);
    }

    /** Where it is declared: an invokable object's __invoke, a method, a function, a closure. */
    private static function declared(callable $callable): \ReflectionFunctionAbstract
    {
        if (is_object($callable) && !$callable instanceof \Closure) {
            return new \ReflectionMethod($callable, '__invoke');
        }
        if (is_array($callable)) {
            return new \ReflectionMethod($callable[0], $callable[1]);
        }
        if (is_string($callable) && str_contains($callable, '::')) {
            return new \ReflectionMethod($callable);
        }

        return self::reflect($callable);
    }

    /**
     * A type from PHPDoc: `@phpstan-return`, `@psalm-return` or `@return` (or `@param` for the
     * parameter named), the type running to the first space outside brackets.
     */
    private static function docType(string $doc, string $tag, ?string $parameter = null): ?string
    {
        foreach (['phpstan-', 'psalm-', ''] as $prefix) {
            $at = 0;
            while (($found = strpos($doc, "@$prefix$tag", $at)) !== false) {
                $at = $found + strlen("@$prefix$tag");
                if (!ctype_space($doc[$at] ?? '')) {
                    continue;
                }
                $type = self::typeAt($doc, $at);
                if ($type === null) {
                    continue;
                }
                if ($parameter === null) {
                    return $type;
                }
                // a @param names its parameter after the type
                $after = substr($doc, $at + strspn($doc, " \t", $at) + strlen($type));
                if (preg_match('/^\s+(?:\.\.\.)?\$(\w+)/', $after, $name) === 1 && $name[1] === $parameter) {
                    return $type;
                }
            }
        }

        return null;
    }

    /** The type starting at a position (after spaces): up to the first space outside <>, {}, (). */
    private static function typeAt(string $doc, int $at): ?string
    {
        $at += strspn($doc, " \t", $at);
        $depth = 0;
        $type = '';
        for ($i = $at; $i < strlen($doc); ++$i) {
            $char = $doc[$i];
            if ($depth === 0 && ctype_space($char)) {
                break;
            }
            $depth += match ($char) {
                '<', '{', '(' => 1,
                '>', '}', ')' => -1,
                default => 0,
            };
            $type .= $char;
        }

        return $type === '' || $type[0] === '$' ? null : $type;
    }

    /**
     * The PHPDoc type, its classes named as in the native type (PHPDoc may use short names): a
     * part naming a class of the native type gets its full name; the rest is kept as written.
     */
    private static function refined(string $native, string $doc): string
    {
        $classes = [];
        foreach (explode('|', str_replace(['(', ')', '?'], '', $native)) as $part) {
            $part = ltrim(trim($part), '\\');
            if (class_exists($part) || interface_exists($part)) {
                $classes[strtolower(ClassName::short($part))] = $part;
            }
        }
        $parts = [];
        foreach (\Turnout\Picture\Types::split($doc) as $part) {
            $bare = ltrim($part, '\\?');
            $name = strtolower((string) preg_replace('/<.*$/s', '', $bare));
            $short = ClassName::short($name);
            $generic = str_contains($bare, '<') ? substr($bare, (int) strpos($bare, '<')) : '';
            $parts[] = isset($classes[$short]) ? $classes[$short] . $generic : $bare;
        }

        return implode('|', $parts);
    }

    /**
     * The classes a handler's parameter names (one, or a union of them); none when it takes any
     * error (no type, or DomainError itself).
     *
     * @return list<class-string>
     */
    public static function accepts(callable $handler): array
    {
        $type = (self::reflect($handler)->getParameters()[0] ?? null)?->getType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : ($type === null ? [] : [$type]);
        $names = [];
        foreach ($types as $named) {
            if ($named instanceof \ReflectionNamedType && !$named->isBuiltin()) {
                /** @var class-string $class a class PHP accepted as the parameter's type */
                $class = $named->getName();
                $names[] = $class;
            }
        }

        return $names;
    }
}
