<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\NoThrow;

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

            return $class->getAttributes(NoThrow::class) !== []
                || ($class->hasMethod('__invoke') && $class->getMethod('__invoke')->getAttributes(NoThrow::class) !== []);
        }

        return self::reflect($callable)->getAttributes(NoThrow::class) !== [];
    }

    public static function input(callable $callable): string
    {
        return (string) (self::reflect($callable)->getParameters()[0] ?? null)?->getType() ?: 'mixed';
    }

    public static function output(callable $callable): string
    {
        return (string) self::reflect($callable)->getReturnType() ?: 'mixed';
    }

    /**
     * The classes a handler's parameter names (one, or a union of them); none when it takes any
     * error (no type, or DomainError itself).
     *
     * @return list<string>
     */
    public static function accepts(callable $handler): array
    {
        $type = (self::reflect($handler)->getParameters()[0] ?? null)?->getType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : ($type === null ? [] : [$type]);
        $names = [];
        foreach ($types as $named) {
            if ($named instanceof \ReflectionNamedType && !$named->isBuiltin()) {
                $names[] = $named->getName();
            }
        }

        return $names;
    }
}
