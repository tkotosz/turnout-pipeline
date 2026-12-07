<?php

declare(strict_types=1);

namespace Pipeline\Internal;

/** @internal */
final class ClassName
{
    /** A class's name without its namespace: `App\Users\Request` → `Request`. */
    public static function short(string $class): string
    {
        $at = strrpos($class, '\\');

        return $at === false ? $class : substr($class, $at + 1);
    }
}
