<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

/** @internal */
final class ClassName
{
    /** A class's name without its namespace: `App\Users\Request` → `Request`. */
    public static function short(string $class): string
    {
        $at = strrpos($class, '\\');

        return $at === false ? $class : substr($class, $at + 1);
    }

    /** A type as written, every class in it without its namespace: `list<App\User>|App\Down` → `list<User>|Down`. */
    public static function shortIn(string $type): string
    {
        return preg_replace('/(?:\\\\?[A-Za-z_]\\w*\\\\)+(?=[A-Za-z_])/', '', $type) ?? $type;
    }
}
