<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Rules\NoThrow;

use Turnout\Pipeline\NoThrow;

final class Plain { public function __construct(public string $value) {} }
final class Marked { #[NoThrow] public function __construct(public string $value) {} }
final class Declared { /** @throws void */ public function __construct(public string $value) {} }
function helper(string $value): string { return $value; }

final class Shout { #[NoThrow] public function __invoke(string $value): string { return "$value!"; } }
final class Loud { public function __invoke(string $value): string { return "$value!"; } }

final class Passes
{
    #[NoThrow]
    public function __invoke(string $value): string
    {
        $marked = new Marked(strtoupper(trim($value)));
        $declared = new Declared($value);

        return $marked->value . $declared->value . $this->shout($value) . ($value === '' ? '' : strlen($value) / 2) . new Shout()($value);
    }

    #[NoThrow]
    private function shout(string $value): string
    {
        return "$value!";
    }
}

#[NoThrow]
final class Reported
{
    public function __invoke(string $value): mixed
    {
        $plain = new Plain($value);
        $length = intdiv(10, strlen($value));
        $decoded = json_decode($value, flags: JSON_THROW_ON_ERROR);

        return [$plain, $length, $decoded, helper($value), 10 % strlen($value), new Loud()($value)];
    }
}

$closure = #[NoThrow] static function (string $value): string {
    throw new \RuntimeException($value);
};
$closureFine = #[NoThrow] static function (string $value): Marked {
    return new Marked($value);
};
$arrowFine = #[NoThrow] static fn (string $value): string => "hello $value";
$arrowCalls = #[NoThrow] static fn (string $value): int => strlen($value);
$arrowMatchesAll = #[NoThrow] static fn (string $s): string => match ($s) { 'a' => 'one', default => 'other' };

final class CallsAClosure
{
    #[NoThrow]
    public function __invoke(string $value): string
    {
        $shout = static fn (string $s): string => helper($s);

        return $shout($value);
    }
}

// @throws void is a claim like the attribute, checked the same way
/** @throws void */
function declaredQuiet(string $value): string
{
    return helper($value);
}

$declaredArrow = /** @throws void */ static fn (string $value): int => strlen($value);
