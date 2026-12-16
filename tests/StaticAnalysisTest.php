<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use PHPUnit\Framework\TestCase;

/**
 * What PHPStan, with the library's extension, says about pipelines: the real `phpstan analyse`
 * an application runs, on fixtures. Type fixtures assert types (`assertType()`): they pass when
 * PHPStan reports nothing. Rule and edge fixtures pass when it reports exactly what is expected.
 */
final class StaticAnalysisTest extends TestCase
{
    public function testThePipelinesHaveTheTypesTheFixturesAssert(): void
    {
        self::assertSame([], $this->analyse('tests/Fixtures/Types'));
    }

    public function testThePartsOfAllAreNamedAndTheirValuesCheckedWhereTheyAreUsed(): void
    {
        // all checked by PHPStan itself, from the PHPDoc: parts without names, a name the next step does not take
        $class = 'Turnout\Pipeline\Tests\Fixtures\Rules';
        $errors = $this->analyse('tests/Fixtures/Rules/all.php');

        self::assertSame([20, 20, 21, 21, 29], array_column($errors, 0));
        self::assertStringStartsWith(
            'Parameter #1 $parts of static method '
            . 'Turnout\Pipeline\Pipeline<mixed,mixed,Turnout\Pipeline\DomainError>::all() '
            . 'expects non-empty-array<string, ',
            $errors[0][1] ?? '',
        );
        self::assertSame(
            "Missing parameter \$orders ($class\\Orders) in call to $class\\UserWithOrders constructor.",
            $errors[2][1] ?? '',
        );
        self::assertSame(
            "Unknown parameter \$order in call to $class\\UserWithOrders constructor.",
            $errors[3][1] ?? '',
        );
        // every part gets the same input: the all takes what every part takes
        self::assertStringEndsWith("expects $class\\Ask, $class\\Job given.", $errors[4][1] ?? '');
    }

    public function testAnAnswerIsCheckedAgainstItsEffect(): void
    {
        $errors = $this->analyse('tests/Fixtures/Rules/answers.php');

        self::assertSame([16, 17], array_column($errors, 0));
        // an answer of another type than the effect's
        self::assertStringContainsString(
            'expects Closure(Turnout\\Pipeline\\Tests\\Fixtures\\Rules\\Answers\\Confirm): (bool|null), '
            . 'Closure(Turnout\\Pipeline\\Tests\\Fixtures\\Rules\\Answers\\Confirm): \'yes\' given.',
            $errors[0][1] ?? '',
        );
        // a function for another effect
        self::assertStringContainsString('Closure(Turnout\\Pipeline\\Progress): true given.', $errors[1][1] ?? '');
    }

    public function testWhatAPipelineTakesIsChecked(): void
    {
        $class = 'Turnout\Pipeline\Tests\Fixtures\Rules\Input';
        $errors = $this->analyse('tests/Fixtures/Rules/input.php');

        self::assertSame([16, 22, 25], array_column($errors, 0));
        // a step must take what the pipeline takes
        self::assertStringEndsWith(
            'expects (callable(string): int)|class-string, Closure(int): int given.',
            $errors[0][1] ?? '',
        );
        // a class that does not exist, by PHPStan itself
        self::assertSame("Class $class\\Usr not found.", $errors[1][1] ?? '');
        // a type is not written as a string
        self::assertStringEndsWith(
            "::for() expects class-string<list<Response>>|Tkotosz\\Types\\Type<list<Response>>, string given.",
            $errors[2][1] ?? '',
        );
        // all of it: a step taking part of a union, from level 7 (PHPStan's partially wrong union types)
        $atSeven = $this->analyse('tests/Fixtures/Rules/input.php', 7);
        self::assertSame([16, 19, 22, 25], array_column($atSeven, 0));
        self::assertStringContainsString(
            "expects (callable($class\\Down|$class\\Taken): $class\\Response)|class-string, Closure($class\\Taken)",
            $atSeven[1][1] ?? '',
        );
    }

    public function testEachTakesAnIterableOfWhatItsPipelineTakes(): void
    {
        $class = 'Turnout\Pipeline\Tests\Fixtures\Rules\EachIterable';
        $errors = $this->analyse('tests/Fixtures/Rules/each-iterable.php');

        self::assertSame([22, 25], array_column($errors, 0));
        self::assertStringEndsWith("expects iterable<$class\\User>, $class\\Orders given.", $errors[0][1] ?? '');
        self::assertStringContainsString("pipe() expects (callable($class\\Orders)", $errors[1][1] ?? '');
    }

    public function testANoThrowClaimIsChecked(): void
    {
        $class = 'Turnout\Pipeline\Tests\Fixtures\Rules\NoThrow';
        $says = 'which does not say it throws nothing (#[NoThrow] or @throws void).';
        $arrow = 'PHPStan cannot check an arrow function call by call: use a closure, or a class.';
        // nothing reported for Passes (marked callees, built-ins, a marked invokable), the marked
        // closure creating a Marked, the arrow functions that call nothing
        self::assertSame([
            [40, "$class\\Reported::__invoke() is #[NoThrow] but calls new $class\\Plain(), $says"],
            [41, "$class\\Reported::__invoke() is #[NoThrow] but throws DivisionByZeroError."],
            [42, "$class\\Reported::__invoke() is #[NoThrow] but throws JsonException."],
            [44, "$class\\Reported::__invoke() is #[NoThrow] but calls __invoke(), $says"],
            [44, "$class\\Reported::__invoke() is #[NoThrow] but calls helper(), $says"],
            [44, "$class\\Reported::__invoke() is #[NoThrow] but throws DivisionByZeroError."],
            [49, 'The closure is #[NoThrow] but throws RuntimeException.'],
            [55, "The arrow function is #[NoThrow] but calls a function. $arrow"],
            [
                65,
                "$class\\CallsAClosure::__invoke() is #[NoThrow] but calls a closure: what the closure calls cannot be "
                . 'checked from where it is called; use a method declaring it throws nothing.',
            ],
            // @throws void is a claim like the attribute
            [73, "$class\\declaredQuiet() is @throws void but calls helper(), $says"],
            [76, "The arrow function is @throws void but calls a function. $arrow"],
        ], $this->analyse('tests/Fixtures/Rules/nothrow.php'));
    }

    public function testAnApplicationThatLeavesAnErrorUnhandledIsReported(): void
    {
        $errors = $this->analyse('tests/Fixtures/Edge');
        $edge = 'Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Edge\Request, '
            . 'Turnout\Pipeline\Tests\Fixtures\Edge\Response, never>';

        self::assertSame([23, 24], array_column($errors, 0));
        // a domain error left
        $left = $errors[0][1] ?? '';
        self::assertStringContainsString("expects $edge", $left);
        self::assertStringContainsString(
            'Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Edge\Missing> given',
            $left,
        );
        // every error handled, but by a handler that may throw: a BrokenPipe of its own is left
        self::assertStringContainsString(
            'Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Edge\Request, '
            . 'Turnout\Pipeline\Tests\Fixtures\Edge\Response, Turnout\Pipeline\BrokenPipe> given',
            $errors[1][1] ?? '',
        );
    }

    /**
     * @return list<array{int, string}> the errors PHPStan reports, line and message (at the level tests/types.neon
     *     sets, or the one given)
     */
    private function analyse(string $path, ?int $level = null): array
    {
        $root = dirname(__DIR__);
        // the result cache does not see changes to the extension: analysed afresh every time
        $command = sprintf(
            'cd %1$s && vendor/bin/phpstan clear-result-cache -c tests/types.neon >/dev/null 2>&1; '
            . 'vendor/bin/phpstan analyse --no-progress --error-format=json -c tests/types.neon %3$s %2$s 2>/dev/null',
            escapeshellarg($root),
            escapeshellarg($path),
            $level === null ? '' : '--level=' . $level,
        );
        $output = json_decode((string) shell_exec($command), true);
        self::assertIsArray($output, 'PHPStan ran');
        self::assertSame(
            [],
            $output['errors'] ?? null,
            'PHPStan itself had no errors (an extension that crashes reports nothing on the files)',
        );
        self::assertIsArray($output['files']);
        $errors = [];
        foreach ($output['files'] as $file) {
            self::assertIsArray($file);
            self::assertIsArray($file['messages']);
            foreach ($file['messages'] as $message) {
                self::assertIsArray($message);
                self::assertIsInt($message['line']);
                self::assertIsString($message['message']);
                $errors[] = [$message['line'], $message['message']];
            }
        }

        return $errors;
    }
}
