<?php

declare(strict_types=1);

// several namespaces in one file, the global one last: a closure is in the namespace written above it

namespace Turnout\Pipeline\Tests\Names\First {

    use Closure;

    final readonly class Here
    {
    }

    final class Closures
    {
        public static function made(): Closure
        {
            return static fn (): null => null;
        }
    }
}

namespace Turnout\Pipeline\Tests\Names\Second {

    use Closure;

    final readonly class Here
    {
    }

    final class Closures
    {
        public static function made(): Closure
        {
            return static fn (): null => null;
        }
    }
}

namespace {

    final class TurnoutNamesGlobalClosures
    {
        public static function made(): Closure
        {
            return static fn (): null => null;
        }
    }
}
