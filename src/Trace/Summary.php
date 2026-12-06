<?php

declare(strict_types=1);

namespace Pipeline\Trace;

use Pipeline\BrokenPipe;
use Pipeline\DomainError;

/**
 * What a trace keeps of a value: its type (a class's short name, `list(3)`, `string`), whether it
 * is a domain error, and, only when values are kept, a short text of it (a scalar, an exception's
 * message). Values may be personal data: they are left out unless asked for.
 */
final class Summary
{
    private const int LONGEST = 90;

    /** how many fields of an object are shown */
    private const int FIELDS = 3;

    /** the whole value, as data: how deep, how many items of a list or fields of an object, how long a string */
    private const int DEPTH = 4;
    private const int ITEMS = 50;
    private const int CHARACTERS = 1000;

    /** @return array{type: string, error?: true, broken?: true, text?: string, full?: mixed} */
    public static function of(mixed $value, bool $values): array
    {
        $summary = ['type' => self::type($value)];
        if ($value instanceof DomainError) {
            $summary['error'] = true;
        }
        if ($value instanceof BrokenPipe) {
            $summary['broken'] = true;
            $summary['type'] = 'BrokenPipe: ' . self::short($value->exception::class);
        }
        if ($values) {
            $text = self::text($value, 2);
            if ($text !== null) {
                $summary['text'] = mb_strlen($text) > self::LONGEST ? mb_substr($text, 0, self::LONGEST - 1) . '…' : $text;
            }
            $summary['full'] = self::full($value, self::DEPTH);
        }

        return $summary;
    }

    /**
     * The value as people read it, short: a string quoted, a number, an object as its class and
     * its first public fields (`Response(status: 409, body: "taken")`), a list by its length; an
     * exception (or a BrokenPipe) as its message. Objects inside are shown down to a depth.
     */
    private static function text(mixed $value, int $depth): ?string
    {
        return match (true) {
            $value instanceof BrokenPipe => $value->exception->getMessage(),
            $value instanceof \Throwable => $value->getMessage(),
            is_string($value) => '"' . (mb_strlen($value) > 40 ? mb_substr($value, 0, 39) . '…' : $value) . '"',
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_array($value) => self::type($value),
            is_object($value) => self::object($value, $depth),
            default => null,
        };
    }

    /**
     * The whole value as data (for JSON): scalars as they are, a list or an array by its items,
     * an object as `{"@": its class, field: …}` (its public fields), an exception by its class and
     * message; down to a depth, a number of items, a length of string (cut: `…`).
     */
    private static function full(mixed $value, int $depth): mixed
    {
        if (is_string($value)) {
            return mb_strlen($value) > self::CHARACTERS ? mb_substr($value, 0, self::CHARACTERS) . '…' : $value;
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof \Throwable) {
            return ['@' => $value::class, 'message' => self::full($value->getMessage(), 0)];
        }
        if ($depth === 0) {
            return is_object($value) ? ['@' => self::short($value::class), '…' => true] : self::type($value);
        }
        if (is_array($value)) {
            $items = [];
            foreach (array_slice($value, 0, self::ITEMS, true) as $key => $item) {
                $items[$key] = self::full($item, $depth - 1);
            }
            if (count($value) > self::ITEMS) {
                $items['…'] = (count($value) - self::ITEMS) . ' more';
            }

            return $items;
        }
        if (is_object($value)) {
            $fields = ['@' => self::short($value::class)];
            $all = get_object_vars($value);
            foreach (array_slice($all, 0, self::ITEMS, true) as $name => $field) {
                $fields[$name] = self::full($field, $depth - 1);
            }
            if (count($all) > self::ITEMS) {
                $fields['…'] = (count($all) - self::ITEMS) . ' more';
            }

            return $fields;
        }

        return get_debug_type($value);
    }

    private static function object(object $value, int $depth): string
    {
        $class = self::short($value::class);
        if ($depth === 0) {
            return $class;
        }
        $fields = [];
        foreach (array_slice(get_object_vars($value), 0, self::FIELDS, true) as $name => $field) {
            $fields[] = "$name: " . (self::text($field, $depth - 1) ?? get_debug_type($field));
        }
        $more = count(get_object_vars($value)) > self::FIELDS ? ', …' : '';

        return $fields === [] ? $class : "$class(" . implode(', ', $fields) . "$more)";
    }

    private static function type(mixed $value): string
    {
        return match (true) {
            is_object($value) => self::short($value::class),
            is_array($value) => (array_is_list($value) ? 'list' : 'array') . '(' . count($value) . ')',
            default => get_debug_type($value),
        };
    }

    private static function short(string $class): string
    {
        $at = strrpos($class, '\\');

        return $at === false ? $class : substr($class, $at + 1);
    }
}
