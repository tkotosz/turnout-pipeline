<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Summary;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Turnout\Pipeline\Trace\Describer;
use Turnout\Pipeline\Trace\Summary;

final readonly class Outer
{
    public function __construct(public Middle $middle)
    {
    }
}

final readonly class Middle
{
    public function __construct(public Inner $inner)
    {
    }
}

final readonly class Inner
{
    public function __construct(public int $value)
    {
    }
}

final readonly class Three
{
    public function __construct(public int $a = 1, public int $b = 2, public int $c = 3)
    {
    }
}

final readonly class Four
{
    public function __construct(public int $a = 1, public int $b = 2, public int $c = 3, public int $d = 4)
    {
    }
}

final class Private_
{
    public int $shown = 1;

    public function __construct(private readonly string $kept = 'inside')
    {
    }

    public function kept(): string
    {
        return $this->kept;
    }
}

final class Broken implements Describer
{
    public function describe(object $value): ?array
    {
        throw new RuntimeException('cannot describe');
    }
}

final class Knows implements Describer
{
    public function describe(object $value): ?array
    {
        return $value instanceof Private_ ? ['kept' => $value->kept()] : null;
    }
}

/** What a trace keeps of a value: short as people read it, whole as data, secrets masked. */
final class SummaryTest extends TestCase
{
    public function testOnlyTheTypeIsKeptUnlessValuesAreAskedFor(): void
    {
        self::assertSame(['type' => 'string'], new Summary()->of('ada'));
        self::assertSame(['type' => 'string', 'text' => '"ada"', 'full' => 'ada'], new Summary(true)->of('ada'));
    }

    public function testEveryKindOfValueIsShownShort(): void
    {
        $text = static fn (mixed $value): mixed => new Summary(true)->of($value)['text'] ?? 'none';

        self::assertSame(
            ['true', 'false', '3', '1.5', 'null', 'list(2)', 'down'],
            [
                $text(true),
                $text(false),
                $text(3),
                $text(1.5),
                $text(null),
                $text([1, 2]),
                $text(new RuntimeException('down')),
            ],
        );
        $resource = fopen('php://memory', 'r');
        self::assertSame('none', $text($resource), 'a value with no text: its type only');
    }

    public function testObjectsInsideAreShownTwoLevelsDown(): void
    {
        self::assertSame(
            'Outer(middle: Middle(inner: Inner))',
            new Summary(true)->of(new Outer(new Middle(new Inner(7))))['text'] ?? null,
        );
    }

    public function testAnObjectShowsItsFirstThreeFields(): void
    {
        $text = static fn (object $value): mixed => new Summary(true)->of($value)['text'] ?? null;

        self::assertSame(
            ['Three(a: 1, b: 2, c: 3)', 'Four(a: 1, b: 2, c: 3, …)'],
            [$text(new Three()), $text(new Four())],
        );
    }

    public function testLongTextIsCutCountingCharactersNotBytes(): void
    {
        $text = static fn (mixed $value): mixed => new Summary(true)->of($value)['text'] ?? null;

        // a string: 40 characters, quoted
        self::assertSame('"' . str_repeat('é', 40) . '"', $text(str_repeat('é', 40)));
        self::assertSame('"x' . str_repeat('é', 38) . '…"', $text('x' . str_repeat('é', 40)));
        // the text as a whole (an exception's message): 90 characters
        self::assertSame(str_repeat('é', 90), $text(new RuntimeException(str_repeat('é', 90))));
        self::assertSame(str_repeat('é', 89) . '…', $text(new RuntimeException(str_repeat('é', 91))));
    }

    public function testTheWholeValueIsCutAtLengthsItemsAndDepth(): void
    {
        $full = static fn (mixed $value): mixed => new Summary(true)->of($value)['full'] ?? null;

        self::assertSame(str_repeat('é', 1000), $full(str_repeat('é', 1000)));
        self::assertSame(str_repeat('é', 999) . '…', $full(str_repeat('é', 1001)));
        self::assertSame(
            ['@' => RuntimeException::class, 'message' => str_repeat('é', 999) . '…'],
            $full(new RuntimeException(str_repeat('é', 1001))),
        );

        self::assertSame(range(1, 50), $full(range(1, 50)));
        self::assertSame([...range(1, 50), '…' => '1 more'], $full(range(1, 51)));

        // five levels down, then only what is there
        self::assertSame([[[[[1]]]]], $full([[[[[1]]]]]));
        self::assertSame([[[[['list(1)']]]]], $full([[[[[[1]]]]]]));
        self::assertSame([[[[[['@' => 'Inner', '…' => true]]]]]], $full([[[[[new Inner(1)]]]]]));
        self::assertSame(
            ['@' => 'Outer', 'middle' => ['@' => 'Middle', 'inner' => ['@' => 'Inner', 'value' => 7]]],
            $full(new Outer(new Middle(new Inner(7)))),
        );
    }

    public function testSecretWordsAreMatchedWhateverTheirCaseAndSeparators(): void
    {
        $summary = new Summary(true, [], ['API_Key', '']);

        self::assertTrue($summary->isSecret('X-Api-Key'));
        self::assertTrue($summary->isSecret('apikey'));
        self::assertFalse($summary->isSecret('name'), 'an empty word is no secret word');
        self::assertSame(
            ['@' => 'Three', 'a' => 1, 'b' => '***', 'c' => 3],
            new Summary(true, [], ['b'])->of(new Three())['full'] ?? null,
        );
        self::assertSame('Three(a: 1, b: ***, c: 3)', new Summary(true, [], ['b'])->of(new Three())['text'] ?? null);
    }

    public function testADescriberThatFailsLeavesTheValueToTheNextOne(): void
    {
        $summary = new Summary(true, [new Broken(), new Knows()]);

        self::assertSame(['@' => 'Private_', 'kept' => 'inside'], $summary->of(new Private_())['full'] ?? null);
        self::assertSame(
            ['@' => 'Private_', 'shown' => 1],
            new Summary(true, [new Broken()])->of(new Private_())['full'] ?? null,
            'none knows it: its public fields',
        );
    }
}
