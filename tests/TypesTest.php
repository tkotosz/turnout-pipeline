<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use PHPUnit\Framework\TestCase;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Export\Types;

/** The types written on steps and handlers, read for the export. */
final class TypesTest extends TestCase
{
    public function testAHandlerNamingNoClassOrDomainErrorTakesEveryError(): void
    {
        self::assertSame([true, true, false, true], [
            Types::takes([], Long::class),
            Types::takes([DomainError::class], Long::class),
            Types::takes([Taken::class], Long::class),
            Types::takes([Taken::class, Long::class], Long::class),
        ]);
    }

    public function testTheClassesOfATypeAreItsPartsThatNameOneGenericsByTheirClass(): void
    {
        self::assertSame([Box::class, Long::class], Types::classes('int|' . Box::class . '<int>|' . Long::class));
    }

    public function testATypeIsShownWithoutNullItsPartsShort(): void
    {
        self::assertSame('Word|int&string', Types::types('?\\' . Word::class . '|(int&string)|null'));
        self::assertSame('mixed', Types::types('null'));
    }
}
