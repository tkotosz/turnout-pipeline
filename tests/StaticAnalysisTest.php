<?php

declare(strict_types=1);

namespace Turnout\Tests;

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
        $class = 'Turnout\Tests\Fixtures\Rules';
        $errors = $this->analyse('tests/Fixtures/Rules/all.php');

        self::assertSame([21, 21, 22, 22, 30], array_column($errors, 0));
        self::assertStringStartsWith('Parameter #1 $parts of static method Turnout\Construct::all() expects non-empty-array<string, ', $errors[0][1] ?? '');
        self::assertSame("Missing parameter \$orders ($class\\Orders) in call to $class\\UserWithOrders constructor.", $errors[2][1] ?? '');
        self::assertSame("Unknown parameter \$order in call to $class\\UserWithOrders constructor.", $errors[3][1] ?? '');
        // every part gets the same input: the all takes what every part takes
        self::assertStringEndsWith("expects $class\\Ask, $class\\Job given.", $errors[4][1] ?? '');
    }

    public function testANamedPipelineTakesWhatItsFirstStepTakes(): void
    {
        $class = 'Turnout\Tests\Fixtures\Rules\Named';
        $errors = $this->analyse('tests/Fixtures/Rules/named.php');

        self::assertSame([13, 18, 21], array_column($errors, 0));
        // the next step must take what the first gives
        self::assertStringEndsWith("expects callable(int<0, max>): 'x', Closure($class\\Email): 'x' given.", $errors[0][1] ?? '');
        // a pipeline from a string is not one from an int
        self::assertStringEndsWith('expects Turnout\Pipeline<int, string, never>, Turnout\Pipeline<string, string, *NEVER*> given.', $errors[1][1] ?? '');
        // nothing to handle before the first step
        self::assertSame('Call to an undefined method Turnout\NamedPipeline::pipeError().', $errors[2][1] ?? '');
    }

    public function testANoThrowClaimIsChecked(): void
    {
        $class = 'Turnout\Tests\Fixtures\Rules\NoThrow';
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
            [65, "$class\\CallsAClosure::__invoke() is #[NoThrow] but calls a closure: what the closure calls cannot be checked from where it is called; use a method declaring it throws nothing."],
            // @throws void is a claim like the attribute
            [73, "$class\\declaredQuiet() is @throws void but calls helper(), $says"],
            [76, "The arrow function is @throws void but calls a function. $arrow"],
        ], $this->analyse('tests/Fixtures/Rules/nothrow.php'));
    }

    public function testAnApplicationThatLeavesAnErrorUnhandledIsReported(): void
    {
        $errors = $this->analyse('tests/Fixtures/Edge');
        $edge = 'Turnout\Pipeline<Turnout\Tests\Fixtures\Edge\Request, Turnout\Tests\Fixtures\Edge\Response, never>';

        self::assertSame([23, 24], array_column($errors, 0));
        // a domain error left
        self::assertStringContainsString("expects $edge", $errors[0][1] ?? '');
        self::assertStringContainsString('Turnout\BrokenPipe|Turnout\Tests\Fixtures\Edge\Missing> given', $errors[0][1] ?? '');
        // every error handled, but by a handler that may throw: a BrokenPipe of its own is left
        self::assertStringContainsString('Turnout\Pipeline<Turnout\Tests\Fixtures\Edge\Request, Turnout\Tests\Fixtures\Edge\Response, Turnout\BrokenPipe> given', $errors[1][1] ?? '');
    }

    /** @return list<array{int, string}> the errors PHPStan reports, line and message */
    private function analyse(string $path): array
    {
        $root = dirname(__DIR__);
        // the result cache does not see changes to the extension: analysed afresh every time
        $command = sprintf(
            'cd %1$s && vendor/bin/phpstan clear-result-cache -c tests/types.neon >/dev/null 2>&1; vendor/bin/phpstan analyse --no-progress --error-format=json -c tests/types.neon %2$s 2>/dev/null',
            escapeshellarg($root),
            escapeshellarg($path),
        );
        $output = json_decode((string) shell_exec($command), true);
        self::assertIsArray($output, 'PHPStan ran');
        self::assertSame([], $output['errors'] ?? null, 'PHPStan itself had no errors (an extension that crashes reports nothing on the files)');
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
