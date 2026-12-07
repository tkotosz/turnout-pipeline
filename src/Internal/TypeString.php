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
}
