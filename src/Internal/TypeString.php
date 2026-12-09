<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

/** @internal A type as written (`list<int|string>|Error`), read as text. */
final class TypeString
{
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

    /**
     * The type arguments of a generic type of this name (`Generator<int, Progress, mixed, User>`,
     * with or without a leading `\`): split at the commas outside brackets. Null for another type.
     *
     * @return list<string>|null
     */
    public static function generic(string $type, string $name): ?array
    {
        $type = trim($type);
        $open = strpos($type, '<');
        if ($open === false || !str_ends_with($type, '>') || strcasecmp(ltrim(substr($type, 0, $open), '\\'), $name) !== 0) {
            return null;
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
                $arguments[] = trim($argument);
                $argument = '';
                continue;
            }
            $argument .= $char;
        }

        return [...$arguments, trim($argument)];
    }
}
