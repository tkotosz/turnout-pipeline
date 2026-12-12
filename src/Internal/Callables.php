<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Stringable;
use Throwable;
use Tkotosz\NoThrow\NoThrow;
use Tkotosz\Types\Type;
use Turnout\Pipeline\Description\TypedOutput;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Effects;
use Turnout\Pipeline\Pipeline;

/** @internal What a step or handler is, read by reflection: its name and its types as written. */
final class Callables
{
    private static function reflect(callable $callable): ReflectionFunction
    {
        return new ReflectionFunction(Closure::fromCallable($callable));
    }

    /**
     * Its class (an invokable object, or a class named for one), its function, or a closure with
     * where it is written.
     *
     * @param callable|class-string $callable
     */
    public static function label(callable|string $callable): string
    {
        if (self::isClass($callable)) {
            return $callable;
        }
        if (is_object($callable) && !$callable instanceof Closure) {
            return $callable::class;
        }
        $function = self::reflect($callable);
        if (!$function->isClosure() || !str_starts_with($function->getName(), '{closure')) {
            $class = $function->getClosureScopeClass();

            return ($class === null ? '' : $class->getName() . '::') . $function->getName();
        }

        return sprintf(
            'closure at %s:%d',
            basename((string) $function->getFileName()),
            (int) $function->getStartLine(),
        );
    }

    /**
     * The name an object gives itself (`__toString()`: a route's `GET /users/{name}`), for when it
     * is given none; null for a closure, a function, or an object without one (a closure is
     * not Stringable). A name is for people
     * to read: one that cannot be had (its `__toString()` threw) is none.
     */
    public static function name(callable|string $callable): ?string
    {
        if (!$callable instanceof Stringable) {
            return null;
        }
        try {
            $name = (string) $callable;
        } catch (Throwable) {
            return null;
        }

        return $name === '' ? null : $name;
    }

    /**
     * Whether it is marked NoThrow: on its class or its __invoke (an invokable object, or a class
     * named for one), or itself.
     *
     * @param callable|class-string $callable
     */
    public static function noThrow(callable|string $callable): bool
    {
        if (self::isClass($callable) || (is_object($callable) && !$callable instanceof Closure)) {
            $class = new ReflectionClass($callable);
            $invoke = $class->hasMethod('__invoke') ? $class->getMethod('__invoke') : null;

            return $class->getAttributes(NoThrow::class) !== []
                || ($invoke !== null && ($invoke->getAttributes(NoThrow::class) !== [] || self::throwsVoid($invoke)));
        }
        $function = self::reflect($callable);

        return $function->getAttributes(NoThrow::class) !== [] || self::throwsVoid($function);
    }

    /** `@throws void` in its PHPDoc: it declares it throws nothing (as PHPStan reads it). */
    private static function throwsVoid(ReflectionFunctionAbstract $function): bool
    {
        // the tag at the start of a PHPDoc line (after `/**` or `*`), not a mention of it in prose
        return preg_match('~(?:^|\n)\s*(?:/\*\*|\*)\s*@throws\s+void\b~', (string) $function->getDocComment()) === 1;
    }

    /**
     * Whether it is marked #[Effects]: a generator yielding effects, driven by the run.
     *
     * @param callable|class-string $callable
     */
    public static function marked(callable|string $callable): bool
    {
        return self::declared($callable)->getAttributes(Effects::class) !== [];
    }

    /**
     * The effects it yields, by class, as its declared yield type names them
     * (`@return \Generator<int, ConfirmDeletion|Progress, mixed, Deleted>`); none when it is not
     * marked #[Effects] or declares no yield type.
     *
     * @param callable|class-string $callable
     * @return list<class-string<Effect<*>>>
     */
    public static function effects(callable|string $callable): array
    {
        if (!self::marked($callable)) {
            return [];
        }
        $yields = self::generator($callable)[0] ?? null;
        $effects = [];
        foreach ($yields === null ? [] : TypeString::split($yields) as $part) {
            $class = (string) preg_replace('/<.*$/s', '', $part);
            if (is_subclass_of($class, Effect::class)) {
                $effects[] = $class;
            }
        }

        return $effects;
    }

    /**
     * What a generator it declares yields and returns, its class names resolved: null when its
     * PHPDoc declares no generic `Generator`.
     *
     * @param callable|class-string $callable
     * @return array{string, string}|null
     */
    private static function generator(callable|string $callable): ?array
    {
        $function = self::declared($callable);
        $doc = self::docType((string) $function->getDocComment(), 'return');
        [$name, $arguments] = TypeString::generic($doc ?? '');
        if ($arguments === [] || strcasecmp(ltrim($name, '\\'), 'Generator') !== 0) {
            return null;
        }
        [$yields, $returns] = match (count($arguments)) {
            1 => [$arguments[0], 'mixed'],
            2, 3 => [$arguments[1], 'mixed'],
            default => [$arguments[1], $arguments[3]],
        };

        return [Names::resolved($yields, $function), Names::resolved($returns, $function)];
    }

    /**
     * Its parameter's type: as written in PHPDoc (`@param list<User> $users`) when there, refining the native one.
     *
     * @param callable|class-string $callable
     */
    public static function input(callable|string $callable): string
    {
        $function = self::declared($callable);
        $parameter = $function->getParameters()[0] ?? null;
        $native = self::native($parameter?->getType(), $function);
        $doc = $parameter === null
            ? null
            : self::docType((string) $function->getDocComment(), 'param', $parameter->getName());

        return $doc === null ? $native : self::refined($native, $doc);
    }

    /**
     * Its return type: as written in PHPDoc (`@return list<User>`) when there, refining the native one.
     *
     * @param callable|class-string $callable
     */
    public static function output(callable|string $callable): string
    {
        if ($callable instanceof TypedOutput) {
            return $callable->outputType();
        }
        if (self::marked($callable)) {
            // a step yielding effects gives what its generator returns
            return self::generator($callable)[1] ?? 'mixed';
        }
        $function = self::declared($callable);
        $native = self::native($function->getReturnType(), $function);
        $doc = self::docType((string) $function->getDocComment(), 'return');

        // a class the native type doesn't name (`T|Taken` of a generic step returning `mixed`),
        // resolved as PHP resolves it: the file's imports, else its namespace
        return $doc === null ? $native : self::refined($native, Names::resolved($doc, $function));
    }

    /**
     * The template types its PHPDoc declares (`@template T`), on its `__invoke()`, method,
     * function or closure, and on the class declaring it: the names its types as written may use,
     * which the step's input binds.
     *
     * @param callable|class-string $callable
     * @return list<string>
     */
    public static function templates(callable|string $callable): array
    {
        $function = self::declared($callable);
        $docs = (string) $function->getDocComment();
        if ($function instanceof ReflectionMethod) {
            $docs .= "\n" . $function->getDeclaringClass()->getDocComment();
        }
        preg_match_all(
            '~(?:^|\n)\s*(?:/\*\*|\*)\s*@(?:phpstan-|psalm-)?template(?:-covariant|-contravariant)?\s+(\w+)~',
            $docs,
            $found,
        );

        return array_values(array_unique($found[1]));
    }

    /**
     * Where it is written: the file and the line of its `__invoke()`, method, function or closure;
     * nulls for one PHP has no file of (a built-in function).
     *
     * @param callable|class-string $callable
     * @return array{?string, ?int}
     */
    public static function location(callable|string $callable): array
    {
        $function = self::declared($callable);
        $file = $function->getFileName();
        $line = $function->getStartLine();

        return $file === false ? [null, null] : [$file, $line === false ? null : $line];
    }

    /**
     * Where the class that made a pipeline is written (its `__invoke()`); nulls for none.
     *
     * @param class-string|null $class
     * @return array{?string, ?int}
     */
    public static function madeAt(?string $class): array
    {
        return $class === null ? [null, null] : self::location($class);
    }

    /**
     * Where it is declared: an invokable object's (or class's) __invoke, a method, a function, a
     * closure.
     *
     * @param callable|class-string $callable
     */
    private static function declared(callable|string $callable): ReflectionFunctionAbstract
    {
        if (self::isClass($callable) || (is_object($callable) && !$callable instanceof Closure)) {
            return new ReflectionMethod($callable, '__invoke');
        }
        if (is_array($callable)) {
            return new ReflectionMethod($callable[0], $callable[1]);
        }
        if (is_string($callable) && str_contains($callable, '::')) {
            return ReflectionMethod::createFromMethodName($callable);
        }

        return self::reflect($callable);
    }

    /**
     * A type from PHPDoc: `@phpstan-return`, `@psalm-return` or `@return` (or `@param` for the
     * parameter named, or `@var`), the type running to the first space outside brackets. A type
     * may go on over lines inside brackets and before a `|` or `&`.
     */
    public static function docType(string $doc, string $tag, ?string $parameter = null): ?string
    {
        $doc = self::docText($doc);
        foreach (['phpstan-', 'psalm-', ''] as $prefix) {
            $at = 0;
            while (($found = strpos($doc, "@$prefix$tag", $at)) !== false) {
                $at = $found + strlen("@$prefix$tag");
                if (!ctype_space($doc[$at] ?? '')) {
                    continue;
                }
                [$type, $end] = self::typeAt($doc, $at) ?? [null, $at];
                if ($type === null) {
                    continue;
                }
                if ($parameter === null) {
                    return $type;
                }
                // a @param names its parameter after the type
                $named = preg_match('/^\s+(?:\.\.\.)?\$(\w+)/', substr($doc, $end), $name) === 1;
                if ($named && $name[1] === $parameter) {
                    return $type;
                }
            }
        }

        return null;
    }

    /** A doc comment's text without the `*` starting each line, so a type can go on over lines. */
    private static function docText(string $doc): string
    {
        return (string) preg_replace('/^[ \t]*\*[ \t]?/m', '', $doc);
    }

    /**
     * The type starting at a position (after spaces) and where it ends: up to the first space
     * outside <>, {}, () that is not followed by a `|` or `&`. Spaces and line breaks inside brackets
     * read as one space (none just inside a bracket), and a comma before a closing bracket is
     * left out, so a type written over several lines reads as written on one.
     *
     * @return array{string, int}|null
     */
    private static function typeAt(string $doc, int $at): ?array
    {
        $at += strspn($doc, " \t", $at);
        $depth = 0;
        $type = '';
        $length = strlen($doc);
        for ($i = $at; $i < $length; $i++) {
            $char = $doc[$i];
            if (ctype_space($char)) {
                $spaces = strspn($doc, " \t\r\n", $i);
                $next = $doc[$i + $spaces] ?? '';
                $joined = in_array($next, ['|', '&'], true);
                if ($depth === 0 && !$joined) {
                    break;
                }
                // inside brackets: one space, none just inside a bracket
                $opened = in_array(substr($type, -1), ['<', '{', '('], true);
                $closing = in_array($next, ['>', '}', ')'], true);
                if (!$joined && !$opened && !$closing) {
                    $type .= ' ';
                }
                $i += $spaces - 1;
                continue;
            }
            $depth += match ($char) {
                '<', '{', '(' => 1,
                '>', '}', ')' => -1,
                default => 0,
            };
            if (in_array($char, ['>', '}', ')'], true) && str_ends_with($type, ',')) {
                $type = substr($type, 0, -1);
            }
            $type .= $char;
        }

        return $type === '' || $type[0] === '$' ? null : [$type, $i];
    }

    /**
     * A native type as written, `self`, `static` and `parent` as the classes they stand for (PHP
     * 8.4 gives the words, later versions the classes); `mixed` for none.
     */
    private static function native(?ReflectionType $type, ReflectionFunctionAbstract $function): string
    {
        $native = (string) $type;
        if ($native === '') {
            return 'mixed';
        }
        if (!$function instanceof ReflectionMethod) {
            return $native;
        }
        $class = $function->getDeclaringClass();
        // PHP accepts `parent` only in a class that has one
        $parent = $class->getParentClass() ?: $class;

        return (string) preg_replace_callback(
            '/\b(?:self|static|parent)\b/',
            static fn (array $word): string => ($word[0] === 'parent' ? $parent : $class)->getName(),
            $native,
        );
    }

    /**
     * The PHPDoc type, its classes named as in the native type (PHPDoc may use short names): a
     * part naming a class of the native type gets its full name; the rest is kept as written.
     */
    private static function refined(string $native, string $doc): string
    {
        $classes = [];
        // the native type's classes: of a union, an intersection, a nullable type (PHP writes them in full)
        foreach (preg_split('/[|&()?]/', $native, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (class_exists($part) || interface_exists($part)) {
                $classes[strtolower(ClassName::short($part))] = $part;
            }
        }
        $parts = [];
        foreach (TypeString::split($doc) as $part) {
            // `?Word`: nullable, kept so
            $nullable = str_starts_with($part, '?') ? '?' : '';
            $bare = ltrim(substr($part, strlen($nullable)), '\\');
            $short = ClassName::short(strtolower((string) preg_replace('/<.*$/s', '', $bare)));
            $generic = str_contains($bare, '<') ? substr($bare, (int) strpos($bare, '<')) : '';
            $parts[] = $nullable . (isset($classes[$short]) ? $classes[$short] . $generic : $bare);
        }

        return implode('|', $parts);
    }

    /**
     * The errors a handler takes, read from its first parameter's type: a class, or a union or an
     * intersection of them (`Taken|Down`, `DomainError&Retryable`, `(Timeout&Retryable)|Down`).
     * Every error when it names no class (no type, `object`, `mixed`), or names `DomainError`.
     *
     * @param callable|class-string $handler
     * @return Type<mixed>
     */
    public static function takes(callable|string $handler): Type
    {
        $type = (self::declared($handler)->getParameters()[0] ?? null)?->getType();

        return ($type === null ? null : self::errors($type)) ?? Type::of(DomainError::class);
    }

    /**
     * The errors a parameter type names; null when it takes any (a type naming no class, or a
     * union with one).
     *
     * @return Type<mixed>|null
     */
    private static function errors(ReflectionType $type): ?Type
    {
        if ($type instanceof ReflectionNamedType) {
            /** @var class-string $class a class PHP accepted as a parameter's type */
            $class = $type->getName();

            return $type->isBuiltin() ? null : Type::of($class);
        }
        if ($type instanceof ReflectionIntersectionType) {
            $all = array_map(self::errors(...), $type->getTypes());
            if (in_array(null, $all, true)) {
                return null;
            }

            // two at a time: Type::allOf() takes two to four
            return array_reduce(
                array_slice($all, 1),
                static fn (Type $both, Type $one): Type => Type::allOf($both, $one),
                $all[0],
            );
        }
        if ($type instanceof ReflectionUnionType) {
            $any = [];
            foreach ($type->getTypes() as $part) {
                // a scalar, an array or null in a union is never an error; object is any
                if ($part instanceof ReflectionNamedType && $part->isBuiltin() && $part->getName() !== 'object') {
                    continue;
                }
                $one = self::errors($part);
                if ($one === null) {
                    return null;
                }
                $any[] = $one;
            }

            return $any === [] ? null : Type::anyOf($any[0], ...array_slice($any, 1));
        }

        return null;
    }

    /**
     * Whether a string names a class or an interface: then it is a step (or what makes a
     * pipeline) named by class, made by the resolver (for an interface, a class implementing
     * it), not a callable string (a function's name, `Class::method`).
     *
     * @phpstan-assert-if-true class-string $given
     */
    public static function isClass(mixed $given): bool
    {
        return is_string($given) && (class_exists($given) || interface_exists($given));
    }

    /**
     * Whether a class makes a pipeline: its `__invoke()` takes nothing and returns a Pipeline.
     *
     * @param class-string $class
     */
    public static function makesAPipeline(string $class): bool
    {
        if (!method_exists($class, '__invoke')) {
            return false;
        }
        $invoke = new ReflectionMethod($class, '__invoke');
        $returns = $invoke->getReturnType();

        return $invoke->getNumberOfParameters() === 0
            && $returns instanceof ReflectionNamedType
            && $returns->getName() === Pipeline::class;
    }
}
