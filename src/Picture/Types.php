<?php

declare(strict_types=1);

namespace Pipeline\Picture;

use Pipeline\DomainError;

/**
 * Reading the types written on steps and handlers, for pictures of pipelines: which parts of a
 * type are domain errors, which errors a handler takes, short names for people.
 */
final class Types
{
    /** @param list<string> $taken the classes a handler takes; none: every error */
    public static function takes(array $taken, string $error): bool
    {
        if ($taken === [] || in_array(DomainError::class, $taken, true)) {
            return true;
        }
        foreach ($taken as $class) {
            if (is_a($error, $class, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the domain error classes in a type as written */
    public static function errorsOf(string $type): array
    {
        return array_values(array_filter(self::classes($type), static fn (string $class): bool => is_a($class, DomainError::class, true)));
    }

    /** @return list<string> the parts of a type as written that are not domain errors */
    public static function valuesOf(string $type): array
    {
        return array_values(array_filter(self::parts($type), static fn (string $part): bool => !is_a($part, DomainError::class, true)));
    }

    /** @return list<string> the classes named in a type as written */
    public static function classes(string $type): array
    {
        // a generic class (`Invalid<InvalidField>`) is its class
        $classes = array_map(static fn (string $part): string => (string) preg_replace('/<.*$/s', '', $part), self::parts($type));

        return array_values(array_filter($classes, static fn (string $part): bool => class_exists($part) || interface_exists($part)));
    }

    /** @return list<string> */
    public static function parts(string $type): array
    {
        return array_values(array_filter(array_map(static fn (string $part): string => ltrim(trim($part, ' ()'), '?\\'), self::split($type)), static fn (string $part): bool => $part !== '' && $part !== 'null'));
    }

    /**
     * A union's parts, split at the `|` outside brackets: `list<int|string>|Error` is two parts.
     *
     * @return list<string>
     */
    public static function split(string $type): array
    {
        $parts = [];
        $depth = 0;
        $part = '';
        foreach (str_split($type) as $char) {
            $depth += match ($char) {
                '<', '{', '(' => 1,
                '>', '}', ')' => -1,
                default => 0,
            };
            if ($char === '|' && $depth === 0) {
                $parts[] = trim($part);
                $part = '';
                continue;
            }
            $part .= $char;
        }

        return [...$parts, trim($part)];
    }

    /** A type as written, with short class names. */
    public static function types(string $type): string
    {
        return implode('|', array_map(self::short(...), self::parts($type))) ?: 'mixed';
    }

    /**
     * What people read for a step: a named step's name; a closure's types (where it is written,
     * its file and line, says nothing about what it does).
     */
    public static function title(string $label, string $input, string $output): string
    {
        return self::isClosure($label) ? self::types($input) . ' → ' . self::types($output) : self::short($label);
    }

    public static function isClosure(string $label): bool
    {
        return str_starts_with($label, 'closure at ');
    }

    public static function short(string $class): string
    {
        $class = preg_replace('/^closure at /', '', $class) ?? $class;

        // every class named, also inside a generic type: list<App\User> → list<User>
        return preg_replace('/(?:\\\\?[A-Za-z_]\\w*\\\\)+(?=[A-Za-z_])/', '', $class) ?? $class;
    }
}
