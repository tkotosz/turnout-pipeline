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
    private const int LONGEST = 60;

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
            $text = match (true) {
                $value instanceof BrokenPipe => $value->exception->getMessage(),
                $value instanceof \Throwable => $value->getMessage(),
                is_string($value) => $value,
                is_int($value), is_float($value) => (string) $value,
                is_bool($value) => $value ? 'true' : 'false',
                default => null,
            };
            if ($text !== null) {
                $summary['text'] = mb_strlen($text) > self::LONGEST ? mb_substr($text, 0, self::LONGEST - 1) . '…' : $text;
            }
        }

        return $summary;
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
