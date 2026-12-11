<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use PHPUnit\Framework\TestCase;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\Internal\Names;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Progress;
use Turnout\Pipeline\Stop;
use Turnout\Pipeline\Tests\Names\Imports;

/** The class names a PHPDoc type uses, in full: by the imports of the file it is written in. */
final class NamesTest extends TestCase
{
    public function testEachKindOfImportNamesItsClassInFull(): void
    {
        $method = new \ReflectionMethod(Imports::class, '__invoke');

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

    public function testWhatIsNoClassImportedStaysAsWritten(): void
    {
        $method = new \ReflectionMethod(Imports::class, '__invoke');

        // a function and a constant imported, a name no class has, a built-in type
        self::assertSame(
            'Importing|IMPORTED|Nothing|int|list<' . Word::class . '>',
            Names::resolved('Importing|IMPORTED|Nothing|int|list<Word>', $method),
        );
    }
}
