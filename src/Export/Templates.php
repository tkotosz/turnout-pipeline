<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Export;

use Turnout\Pipeline\Internal\TypeString;

/**
 * @internal A generic step's template types, bound by what it is given: `@param T $in` given a
 * `Matched<array{id: int}>` binds `T`, so its `@return Negotiated<T>` reads
 * `Negotiated<Matched<array{id: int}>>`. Types as written, short names; matched as text, by a
 * template standing for a whole type or for a generic class's type argument
 * (`Matched<TParams>` given `Matched<array{id: int}>`).
 */
final class Templates
{
    /**
     * @param list<string> $templates the names declared
     * @param string $pattern the step's input type as written
     * @param list<string> $given the types it is given, as the stage before gives them
     * @return array<string, string> each name bound, to a type
     */
    public static function bind(array $templates, string $pattern, array $given): array
    {
        if ($templates === [] || $given === []) {
            return [];
        }
        $bound = [];
        $whole = trim($pattern);
        if (in_array($whole, $templates, true)) {
            return [$whole => implode('|', $given)];
        }
        $parts = [];
        foreach ($given as $type) {
            foreach (TypeString::split($type) as $part) {
                $parts[] = $part;
            }
        }
        foreach (TypeString::split($pattern) as $wanted) {
            [$class, $arguments] = self::generic($wanted);
            if ($arguments === []) {
                continue;
            }
            foreach ($parts as $part) {
                [$givenClass, $givenArguments] = self::generic($part);
                if ($givenClass !== $class || count($givenArguments) !== count($arguments)) {
                    continue;
                }
                foreach ($arguments as $i => $argument) {
                    $argument = trim($argument);
                    if (in_array($argument, $templates, true) && !isset($bound[$argument])) {
                        $bound[$argument] = trim($givenArguments[$i]);
                    }
                }
            }
        }

        return $bound;
    }

    /**
     * The types with the names bound replaced; a part that was a name alone becomes the parts of
     * what it is bound to (`T|NotAllowed`, T bound to `A|B`: `A`, `B`, `NotAllowed`).
     *
     * @param list<string> $types
     * @param array<string, string> $bound
     * @return list<string>
     */
    public static function apply(array $types, array $bound): array
    {
        if ($bound === []) {
            return $types;
        }
        $applied = [];
        foreach ($types as $type) {
            foreach (TypeString::split(self::replaced($type, $bound)) as $part) {
                $applied[] = $part;
            }
        }

        return array_values(array_unique($applied));
    }

    /**
     * A type with the names bound replaced, as one type.
     *
     * @param array<string, string> $bound
     */
    public static function replaced(string $type, array $bound): string
    {
        if ($bound === []) {
            return $type;
        }
        $names = implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), array_keys($bound)));

        // a name alone: not part of a longer name, a class's namespace, a variable or a shape's key
        return (string) preg_replace_callback("~(?<![\\w\\\\$])($names)(?![\\w\\\\]|\\s*:)~", static fn (array $m): string => $bound[$m[1]], $type);
    }

    /**
     * A generic class and its type arguments, split at the commas outside brackets; no arguments
     * for any other type.
     *
     * @return array{string, list<string>}
     */
    private static function generic(string $type): array
    {
        $type = trim($type);
        $open = strpos($type, '<');
        if ($open === false || !str_ends_with($type, '>')) {
            return [$type, []];
        }
        $arguments = [];
        $depth = 0;
        $argument = '';
        foreach (str_split(substr($type, $open + 1, -1)) as $char) {
            $depth += match ($char) {
                '<', '{', '(' => 1,
                '>', '}', ')' => -1,
                default => 0,
            };
            if ($char === ',' && $depth === 0) {
                $arguments[] = $argument;
                $argument = '';
                continue;
            }
            $argument .= $char;
        }

        return [substr($type, 0, $open), [...$arguments, $argument]];
    }
}
