<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use Generator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\ComponentDescription;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Effects;
use Turnout\Pipeline\Export\ComponentExport;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Progress;

/** A class described on its own, before any pipeline names it: what a planner lists. */
final class ComponentTest extends TestCase
{
    public function testAComponentIsReadAsAStepNamedByClassIs(): void
    {
        $described = ComponentDescription::of(CheckLength::class);

        self::assertEquals(new ComponentDescription(
            CheckLength::class,
            'component',
            Word::class,
            Word::class . '|' . Long::class . '|' . Empty_::class,
            false,
            dirname(__DIR__) . '/tests/CheckLength.php',
            10,
        ), $described);
    }

    public function testItsExportSplitsTheValueFromTheDomainErrors(): void
    {
        $exported = ComponentExport::of(ComponentDescription::of(CheckLength::class), dirname(__DIR__));

        self::assertSame([
            'kind' => 'component',
            'title' => 'CheckLength',
            'detail' => CheckLength::class,
            'file' => 'tests/CheckLength.php',
            'line' => 10,
            'inputType' => 'Word',
            'value' => ['Word'],
            'errors' => ['Long', 'Empty_'],
            'breaks' => true,
        ], array_diff_key($exported, ['types' => true]));
        self::assertSame(['Empty_', 'Long', 'Word'], array_keys($exported['types'] ?? []));
        self::assertSame(
            ['name' => Word::class, 'kind' => 'class', 'file' => 'tests/Word.php', 'line' => 7],
            array_diff_key($exported['types']['Word'] ?? [], ['fields' => true]),
        );
    }

    public function testItSaysWhatAStageOfThatClassSays(): void
    {
        $stage = PipelineExport::of(Pipeline::for(Word::class)->pipe(CheckLength::class)->describe())['stages'][0];
        $component = ComponentExport::of(ComponentDescription::of(CheckLength::class));

        foreach (['title', 'detail', 'file', 'line', 'inputType', 'value', 'errors', 'breaks'] as $key) {
            self::assertSame($stage[$key], $component[$key] ?? null, $key);
        }
        self::assertSame('CheckLength.php', $component['file'] ?? null, 'with no root, the file by its name');
    }

    public function testANoThrowComponentDoesNotBreak(): void
    {
        self::assertFalse(ComponentExport::of(ComponentDescription::of(QuietCheck::class))['breaks']);
        self::assertTrue(ComponentDescription::of(QuietCheck::class)->noThrow);
    }

    public function testAComponentYieldingEffectsGivesWhatItsGeneratorReturns(): void
    {
        $exported = ComponentExport::of(ComponentDescription::of(AskFirst::class));

        self::assertSame(
            [['Word'], ['Long'], ['ConfirmLong', 'Progress']],
            [$exported['value'], $exported['errors'], $exported['effects'] ?? null],
        );
        self::assertSame([ConfirmLong::class, Progress::class], ComponentDescription::of(AskFirst::class)->effects);
        self::assertArrayHasKey('ConfirmLong', $exported['types'] ?? []);
    }

    public function testAGenericComponentKeepsItsTemplateTypesAsWritten(): void
    {
        $exported = ComponentExport::of(ComponentDescription::of(KeepIt::class));

        self::assertSame(
            ['T', ['Box<T>'], ['T']],
            [$exported['inputType'], $exported['value'], $exported['templates'] ?? null],
        );
    }

    public function testAClassMakingAPipelineIsReadFromItsDeclaredPipeline(): void
    {
        $described = ComponentDescription::of(ShortWord::class);
        $exported = ComponentExport::of($described);

        self::assertSame(
            ['pipeline', Word::class, 'string|' . NotAccepted::class, false],
            [$described->kind, $described->inputType, $described->outputType, $described->noThrow],
        );
        self::assertSame(
            ['pipeline', 'ShortWord', 'Word', ['string'], ['NotAccepted'], true],
            [
                $exported['kind'],
                $exported['title'],
                $exported['inputType'],
                $exported['value'],
                $exported['errors'],
                $exported['breaks'],
            ],
        );
        self::assertSame([], $described->templates);
    }

    public function testAPipelineNoBrokenPipeLeavesDoesNotBreak(): void
    {
        $exported = ComponentExport::of(ComponentDescription::of(AnswerLong::class));

        // its value is the error it took: on the error track, as a nested pipeline's is
        self::assertSame([[], ['Long'], false], [$exported['value'], $exported['errors'], $exported['breaks']]);
        self::assertSame(Long::class, ComponentDescription::of(AnswerLong::class)->outputType, 'named once');
    }

    public function testAPipelineGivingNothingGivesNever(): void
    {
        $described = ComponentDescription::of(AlwaysBreaks::class);

        self::assertSame(['never', false], [$described->outputType, $described->noThrow]);
        self::assertSame(['never'], ComponentExport::of($described)['value']);
    }

    public function testAGenericDomainErrorIsAnError(): void
    {
        $exported = ComponentExport::of(ComponentDescription::of(CheckAll::class));

        self::assertSame([['Word'], ['Invalid']], [$exported['value'], $exported['errors']]);
        $step = ComponentExport::of(ComponentDescription::of(CheckWordStep::class));
        self::assertSame([['Word'], ['Invalid', 'Long']], [$step['value'], $step['errors']], 'each error once');
    }

    public function testAPipelineWithoutItsTypesDeclaredTakesAndGivesMixed(): void
    {
        $described = ComponentDescription::of(Undeclared::class);

        self::assertSame(
            ['pipeline', 'mixed', 'mixed', false],
            [$described->kind, $described->inputType, $described->outputType, $described->noThrow],
        );
        self::assertSame(['mixed'], ComponentExport::of($described)['value']);
    }

    public function testAnInterfaceIsDescribedAsTheClassesImplementingItAre(): void
    {
        $exported = ComponentExport::of(ComponentDescription::of(ChecksWords::class));

        self::assertSame(['component', 'Word', ['Word'], ['Long']], [
            $exported['kind'],
            $exported['inputType'],
            $exported['value'],
            $exported['errors'],
        ]);
    }

    public function testAFileOutsideTheRootIsLeftOut(): void
    {
        $exported = ComponentExport::of(ComponentDescription::of(CheckLength::class), '/nowhere');

        self::assertArrayNotHasKey('file', $exported);
        self::assertArrayNotHasKey('line', $exported);
        self::assertArrayNotHasKey('file', $exported['types']['Word'] ?? []);
    }

    public function testARootMayEndWithASlash(): void
    {
        $exported = ComponentExport::of(ComponentDescription::of(CheckLength::class), dirname(__DIR__) . '/');

        self::assertSame('tests/CheckLength.php', $exported['file'] ?? null);
    }

    public function testAComponentGivingNoClassHasNoTypes(): void
    {
        self::assertArrayNotHasKey('types', ComponentExport::of(ComponentDescription::of(Count::class)));
    }

    public function testANameOfNoClassIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('describe: App\Nowhere is no class or interface');

        ComponentDescription::of('App\Nowhere');
    }

    public function testAClassWithoutInvokeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('describe: ' . Word::class . ' has no __invoke()');

        ComponentDescription::of(Word::class);
    }
}

final class QuietCheck
{
    #[NoThrow]
    public function __invoke(Word $word): Word|Empty_
    {
        return $word->value === '' ? new Empty_() : $word;
    }
}

/** @implements Effect<bool> */
final readonly class ConfirmLong implements Effect
{
}

final class AskFirst
{
    /** @return Generator<int, ConfirmLong|Progress, mixed, Word|Long> */
    #[Effects]
    public function __invoke(Word $word): Generator
    {
        yield new ConfirmLong();

        return strlen($word->value) > 10 ? new Long() : $word;
    }
}

/** @template T */
final class KeepIt
{
    /**
     * @param T $value
     * @return Box<T>
     */
    public function __invoke(mixed $value): Box
    {
        return new Box($value);
    }
}

/** Makes a pipeline: a long word's error answered, given back as it is. */
final class AnswerLong
{
    /** @return Pipeline<Long, Long, never> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Long::class)->tee(#[NoThrow] static function (Long $e): void {
        });
    }
}

/** Makes a pipeline: every check of a word. */
final class CheckAll
{
    /** @return Pipeline<Word, Word, Invalid<Long>|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Word::class)
            ->pipe(Pipeline::validateAll(['length' => Pipeline::for(Word::class)->pipe(new CheckLong())]))
            ->pipe(static fn (array $checked): Word => $checked['length']);
    }
}

final class CheckLong
{
    public function __invoke(Word $word): Word|Long
    {
        return strlen($word->value) > 10 ? new Long() : $word;
    }
}

/** Makes a pipeline: one that gives nothing, its step always throwing. */
final class AlwaysBreaks
{
    /** @return Pipeline<Word, never, BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Word::class)->pipe(static fn (Word $w): never => throw new RuntimeException('broken'));
    }
}

/** Makes a pipeline, its types not declared. */
final class Undeclared
{
    // @phpstan-ignore missingType.generics (what is described: a pipeline without its types)
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Word::class);
    }
}

interface ChecksWords
{
    public function __invoke(Word $word): Word|Long;
}

final class Count
{
    public function __invoke(string $text): int
    {
        return strlen($text);
    }
}
