<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionFunction;
use ReflectionMethod;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\Internal\Names;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Progress;
use Turnout\Pipeline\Stop;
use Turnout\Pipeline\Tests\Names\First\Closures as FirstClosures;
use Turnout\Pipeline\Tests\Names\First\Here as FirstHere;
use Turnout\Pipeline\Tests\Names\Imports;
use Turnout\Pipeline\Tests\Names\Second\Closures as SecondClosures;
use Turnout\Pipeline\Tests\Names\Second\Here as SecondHere;
use TurnoutNamesGlobalClosures;

/** The class names a PHPDoc type uses, in full: by the imports of the file it is written in. */
final class NamesTest extends TestCase
{
    public function testEachKindOfImportNamesItsClassInFull(): void
    {
        $method = new ReflectionMethod(Imports::class, '__invoke');

        self::assertSame(
            implode(
                '|',
                [
                    Word::class,
                    BrokenPipe::class,
                    Invalid::class,
                    PipelineExport::class,
                    Progress::class,
                    Stop::class,
                    Imports::class,
                    Pipeline::class,
                ],
            ),
            Names::resolved(
                'Word|BrokenPipe|Problems|Exporting\PipelineExport|Progress|Stop|Imports|\Turnout\Pipeline\Pipeline',
                $method,
            ),
        );
    }

    public function testAClosureIsInTheNamespaceItsFileDeclaresAboveIt(): void
    {
        require_once __DIR__ . '/Names/Namespaces.php';

        self::assertSame(
            [FirstHere::class, SecondHere::class, 'Here'],
            [
                Names::resolved('Here', new ReflectionFunction(FirstClosures::made())),
                Names::resolved('Here', new ReflectionFunction(SecondClosures::made())),
                Names::resolved('Here', new ReflectionFunction(TurnoutNamesGlobalClosures::made())),
            ],
            'PHP gives a closure no namespace: each the one declared above it, the global one none',
        );
    }

    public function testWhatIsNoClassImportedStaysAsWritten(): void
    {
        $method = new ReflectionMethod(Imports::class, '__invoke');

        // a function and a constant imported, a name no class has, a built-in type
        self::assertSame(
            'Importing|IMPORTED|Nothing|int|list<' . Word::class . '>',
            Names::resolved('Importing|IMPORTED|Nothing|int|list<Word>', $method),
        );
    }
}
