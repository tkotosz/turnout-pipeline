<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Export;

use Closure;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionProperty;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\ComponentDescription;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Internal\Callables;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;

/**
 * @internal What a pipeline's document says about the classes its type names stand for, for a
 * reader to show (a viewer's panel): each class a stage takes or gives (values, domain errors, a
 * generic's arguments), and the library's own errors, by its short name as the document writes it
 * (a component's: only the classes it takes, gives and yields):
 *
 *     "UserAlreadyExists": {"name": "App\\Domain\\UserAlreadyExists", "kind": "class",
 *       "file": "src/Domain/UserAlreadyExists.php", "line": 9,
 *       "summary": "A user with this email address is kept already.",
 *       "fields": [{"name": "email", "type": "string"}]}
 *
 * - `kind`: class, interface or enum. `file` and `line` as a stage's (left out when the file
 *   cannot be given; PHP's own classes have none).
 * - `summary`: the first sentence of its doc comment, when it has one.
 * - `fields` (a class): its public properties and their types, the doc comment's type when it
 *   says more (`list<string>` for an `array`); `cases` (an enum): its cases.
 * - Two classes with the same short name: neither is listed (the document's names cannot tell
 *   them apart).
 */
final class TypeTable
{
    private function __construct()
    {
    }

    /**
     * @param Closure(string): ?string $file where a file is given (relative to the project), or null
     * @return array<string, array<string, mixed>>
     */
    public static function of(PipelineDescription $pipeline, Closure $file): array
    {
        return self::table([
            ...self::classesIn($pipeline),
            NotAccepted::class,
            NoneAccepted::class,
            Invalid::class,
            BrokenPipe::class,
        ], $file);
    }

    /**
     * A component's: the classes it takes, gives and yields, only.
     *
     * @param Closure(string): ?string $file where a file is given (relative to the project), or null
     * @return array<string, array<string, mixed>>
     */
    public static function ofComponent(ComponentDescription $component, Closure $file): array
    {
        return self::table([
            ...self::named($component->inputType),
            ...self::named($component->outputType),
            ...$component->effects,
        ], $file);
    }

    /**
     * @param list<class-string> $classes
     * @param Closure(string): ?string $file
     * @return array<string, array<string, mixed>>
     */
    private static function table(array $classes, Closure $file): array
    {
        $byShort = [];
        foreach (array_unique($classes) as $class) {
            $byShort[Types::short($class)][] = $class;
        }
        ksort($byShort);
        $table = [];
        foreach ($byShort as $short => $named) {
            if (count($named) === 1) {
                $table[$short] = self::entry($named[0], $file);
            }
        }

        return $table;
    }

    /**
     * Every class named in the types a pipeline's stages take and give, and in the pipelines they
     * hold.
     *
     * @return list<class-string>
     */
    private static function classesIn(PipelineDescription $pipeline): array
    {
        $classes = self::named($pipeline->inputType);
        foreach ($pipeline->steps as $step) {
            $classes = [
                ...$classes,
                ...self::named($step->inputType),
                ...self::named($step->outputType),
                ...$step->effects,
            ];
            foreach ($step->holds as $held) {
                $classes = [...$classes, ...self::classesIn($held)];
            }
        }

        // each once: of() takes them together
        return $classes;
    }

    /**
     * The classes, interfaces and enums a type as written names, a generic's arguments included.
     *
     * @return list<class-string>
     */
    private static function named(string $type): array
    {
        preg_match_all('/\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*/', $type, $matches);
        $named = [];
        foreach ($matches[0] as $name) {
            $name = ltrim($name, '\\');
            // class_exists() is true for an enum too
            if (class_exists($name) || interface_exists($name)) {
                $named[] = $name;
            }
        }

        return $named;
    }

    /**
     * @param class-string $class
     * @param Closure(string): ?string $file
     * @return array<string, mixed>
     */
    private static function entry(string $class, Closure $file): array
    {
        $reflection = new ReflectionClass($class);
        $entry = [
            'name' => $reflection->getName(),
            'kind' => $reflection->isInterface() ? 'interface' : ($reflection->isEnum() ? 'enum' : 'class'),
        ];
        $path = $reflection->getFileName();
        $at = $path === false ? null : $file($path);
        if ($at !== null) {
            $entry['file'] = $at;
            $entry['line'] = $reflection->getStartLine();
        }
        $summary = self::summary((string) $reflection->getDocComment());
        if ($summary !== null) {
            $entry['summary'] = $summary;
        }
        if ($reflection->isEnum()) {
            $entry['cases'] = array_map(
                static fn (ReflectionClassConstant $case): string => $case->getName(),
                array_values(array_filter(
                    $reflection->getReflectionConstants(),
                    static fn (ReflectionClassConstant $c): bool => $c->isEnumCase(),
                )),
            );
        } elseif (!$reflection->isInterface()) {
            $fields = self::fields($reflection);
            if ($fields !== []) {
                $entry['fields'] = $fields;
            }
        }

        return $entry;
    }

    /**
     * The first sentence of a doc comment, its tags left out; null for none.
     */
    private static function summary(string $comment): ?string
    {
        $lines = [];
        foreach (preg_split('/\R/', $comment) ?: [] as $line) {
            // without the comment's `/**`, `*` and `*/`
            $line = trim((string) preg_replace(['#^\s*(?:/\*\*|\*/|\*)?#', '#\*/\s*$#'], '', $line));
            if (str_starts_with($line, '@')) {
                break;
            }
            if ($line === '' && $lines !== []) {
                break;
            }
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        $text = implode(' ', $lines);
        if ($text === '') {
            return null;
        }

        return preg_match('/(.+?[.!?])(\s|$)/', $text, $first) === 1 ? $first[1] : $text;
    }

    /**
     * A class's public properties and their types: the doc comment's (`@var`, or the constructor's
     * `@param` for a promoted one) when it has one, else the declared type.
     *
     * @param ReflectionClass<object> $class
     * @return list<array{name: string, type: string}>
     */
    private static function fields(ReflectionClass $class): array
    {
        $constructor = (string) $class->getConstructor()?->getDocComment();
        $fields = [];
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $type = Callables::docType((string) $property->getDocComment(), 'var')
                ?? Callables::docType($constructor, 'param', $property->getName())
                ?? (string) $property->getType();
            $fields[] = ['name' => $property->getName(), 'type' => Types::short($type === '' ? 'mixed' : $type)];
        }

        return $fields;
    }
}
