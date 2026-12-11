<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use PHPUnit\Framework\TestCase;
use Turnout\Pipeline\Export\Templates;
use Turnout\Pipeline\Internal\TypeString;

/** Types as written, read as text: split, taken apart, their template names bound and replaced. */
final class TypesAsTextTest extends TestCase
{
    public function testAUnionIsSplitAtTheBarsOutsideBrackets(): void
    {
        self::assertSame(
            ['list<int|string>', 'array{a: int|string}', '(A|B)[]', 'Error'],
            TypeString::split('list<int|string>|array{a: int|string}| (A|B)[] |Error'),
        );
        self::assertSame(['Word'], TypeString::split('Word'));
    }

    public function testAGenericTypeIsItsNameAndItsArgumentsSplitAtTheCommasOutsideBrackets(): void
    {
        self::assertSame(
            ['Box', ['int', 'list<array{a: int, b: int}>', 'callable(int, int): void']],
            TypeString::generic(' Box<int, list<array{a: int, b: int}>, callable(int, int): void> '),
        );
        self::assertSame(['Word', []], TypeString::generic('Word'));
        self::assertSame(['Box<int', []], TypeString::generic('Box<int'), 'not closed: not generic');
    }

    public function testATemplateAloneIsBoundToEverythingGiven(): void
    {
        self::assertSame(['T' => 'Word|Long'], Templates::bind(['T'], 'T', ['Word', 'Long']));
        self::assertSame([], Templates::bind(['T'], 'T', []), 'nothing given: nothing bound');
        self::assertSame([], Templates::bind([], 'T', ['Word']), 'no template');
    }

    public function testATemplateInsideAGenericTypeIsBoundByTheSameGenericTypeGiven(): void
    {
        self::assertSame(['K' => 'int', 'V' => 'Word'], Templates::bind(['K', 'V'], 'Pair<K, V>', ['Pair<int, Word>']));
        self::assertSame(
            ['T' => 'Word'],
            Templates::bind(['T'], 'Pair<int, T>', ['Pair<int, Word>']),
            'a type that is no template is not bound',
        );
        self::assertSame(
            ['T' => 'Word'],
            Templates::bind(['T'], 'Word|Box<T>', ['Other<Long>|Box<Word>', 'Box<Long>']),
            'past the parts that do not match, the first one that does',
        );
        self::assertSame([], Templates::bind(['T'], 'Box<T>', ['Box<int, Word>']), 'not as many arguments');
    }

    public function testABoundNameIsReplacedWhereItStandsAlone(): void
    {
        self::assertSame(
            'list<Word>|Word|TT|Foo\T|$T|array{T: int}',
            Templates::replaced('list<T>|T|TT|Foo\T|$T|array{T: int}', ['T' => 'Word']),
        );
        self::assertSame('list<T>', Templates::replaced('list<T>', []));
    }

    public function testTypesWithABoundNameReplacedGiveEachOfTheirPartsOnce(): void
    {
        self::assertSame(['Word', 'Long'], Templates::apply(['Word|T'], ['T' => 'Word|Long']));
        self::assertSame(['A|B', 'C'], Templates::apply(['A|B', 'C'], []), 'nothing bound: as they are');
    }
}
