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
        return self::splitAt($type, '|');
    }

    /**
     * A type's name and its type arguments, split at the commas outside brackets:
     * `Generator<int, Progress, mixed, User>` is `Generator` and four arguments. A type that is not
     * generic has none.
     *
     * @return array{string, list<string>}
     */
    public static function generic(string $type): array
    {
        $type = trim($type);
        $open = strpos($type, '<');
        if ($open === false || !str_ends_with($type, '>')) {
            return [$type, []];
        }

        return [substr($type, 0, $open), self::splitAt(substr($type, $open + 1, -1), ',')];
    }

    /**
     * The parts between the separators outside brackets (`<>`, `{}`, `()`), each trimmed.
     *
     * @return list<string>
     */
    private static function splitAt(string $type, string $separator): array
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
            if ($char === $separator && $depth === 0) {
                $parts[] = trim($part);
                $part = '';
                continue;
            }
            $part .= $char;
        }

        return [...$parts, trim($part)];
    }
}
