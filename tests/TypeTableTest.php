<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\TypeTable;

use PHPUnit\Framework\TestCase;
use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Export\PipelineExport;

/** First sentence. Second sentence. */
final readonly class Sentences
{
}

/**
 * A summary that
 * runs on two lines
 *
 * A second paragraph.
 */
final readonly class Paragraphs
{
}

/**
 * A summary before a tag
 * @internal
 * not part of it.
 */
final readonly class Tagged
{
}

final readonly class Undocumented
{
}

/** A class with fields typed by their doc comments. */
final readonly class Fields
{
    /**
     * The labels.
     *
     * @var list<string>
     * @see Fields::$counts
     */
    public array $labels;

    /**
     * @var array{
     *     name: string,
     *     tags: list<string>,
     * }
     */
    public array $shape;

    /**
     * @param array<string, int> $counts by name
     * @param list<int>
     *     |null $limits
     */
    public function __construct(public array $counts, public ?array $limits = null, public int $plain = 0)
    {
        $this->shape = ['name' => '', 'tags' => []];
        $this->labels = [];
    }
}

interface Named
{
}

enum Colour
{
    public const self DEFAULT = self::Red;

    case Red;
    case Green;
}

/** @implements Effect<bool> */
final readonly class Asked implements Effect
{
}

/** What a pipeline's document says about the classes its type names stand for. */
final class TypeTableTest extends TestCase
{
    public function testEveryClassNamedIsInTheTableSortedByShortName(): void
    {
        $types = self::types(
            new StepDescription('step', 'A', Sentences::class, Paragraphs::class . '|' . Tagged::class),
            new StepDescription(
                'step',
                'B',
                'list<' . Named::class . '>',
                '\\' . Colour::class . '|' . Colour::class,
                effects: [Asked::class],
            ),
            new StepDescription(
                'pipeline',
                'C',
                'mixed',
                'mixed',
                [new PipelineDescription(
                    'Held',
                    Fields::class,
                    [new StepDescription('step', 'D', 'mixed', Undocumented::class)],
                )],
            ),
        );

        self::assertSame(
            [
                'Asked',
                'BrokenPipe',
                'Colour',
                'Fields',
                'Invalid',
                'Named',
                'NoneAccepted',
                'NotAccepted',
                'Paragraphs',
                'Sentences',
                'Tagged',
                'Undocumented',
            ],
            array_keys($types),
        );
        self::assertSame(['interface', 'enum'], [$types['Named']['kind'] ?? null, $types['Colour']['kind'] ?? null]);
        self::assertSame(['Red', 'Green'], $types['Colour']['cases'] ?? null);
    }

    public function testAClassIsSummedUpByTheFirstSentenceOfItsDocComment(): void
    {
        $types = self::types(new StepDescription(
            'step',
            'A',
            Sentences::class,
            Paragraphs::class . '|' . Tagged::class . '|' . Undocumented::class,
        ));

        self::assertSame(
            ['First sentence.', 'A summary that runs on two lines', 'A summary before a tag'],
            [
                $types['Sentences']['summary'] ?? null,
                $types['Paragraphs']['summary'] ?? null,
                $types['Tagged']['summary'] ?? null,
            ],
        );
        self::assertArrayNotHasKey('summary', $types['Undocumented'] ?? []);
    }

    public function testAFieldIsTypedByItsDocCommentOrItsConstructorsOrAsDeclared(): void
    {
        $types = self::types(new StepDescription('step', 'A', Fields::class, 'mixed'));

        self::assertSame([
            ['name' => 'labels', 'type' => 'list<string>'],
            ['name' => 'shape', 'type' => 'array{name: string, tags: list<string>}'],
            ['name' => 'counts', 'type' => 'array<string, int>'],
            ['name' => 'limits', 'type' => 'list<int>|null'],
            ['name' => 'plain', 'type' => 'int'],
        ], $types['Fields']['fields'] ?? null);
    }

    /** @return array<string, array<string, mixed>> */
    private static function types(StepDescription ...$steps): array
    {
        return PipelineExport::of(new PipelineDescription('P', 'mixed', array_values($steps)))['types'] ?? [];
    }
}
