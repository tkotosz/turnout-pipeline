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

    /** @return array{type: string, error?: true, broken?: true, text?: string} */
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
