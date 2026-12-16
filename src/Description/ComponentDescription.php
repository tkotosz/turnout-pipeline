<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Description;

use InvalidArgumentException;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Internal\Callables;
use Turnout\Pipeline\Internal\TypeString;

/**
 * A class to build pipelines with, described on its own, before any pipeline names it (what a
 * project has to plan a pipeline with). Its `kind`:
 *
 * - `component`: a class whose `__invoke()` is a step, a tee or a handler, read as a step named
 *   by class is: its parameter's type (`inputType`), its return type (`outputType`: the value and
 *   the domain errors together; for one marked #[Effects], what its generator returns), whether
 *   it is marked NoThrow, the effects it yields, the template types its PHPDoc declares.
 * - `pipeline`: a class whose `__invoke()` takes nothing and returns a Pipeline (it makes one).
 *   What it makes is read from its declared return type, `@return Pipeline<In, Out, Errors>` (the
 *   type PHPStan checks against the pipeline it makes): `inputType` is `In`, `outputType` is
 *   `Out|Errors` without `BrokenPipe`, and it is `noThrow` when `Errors` names no `BrokenPipe`
 *   (none leaves it). Nothing is made: no object, no pipeline, no dependency asked for. Without
 *   that PHPDoc: `mixed`, `mixed`, and not NoThrow.
 *
 * Types are as written, classes by their full names. `file` and `line`: where its `__invoke()` is
 * written (absolute, as PHP knows it).
 */
final readonly class ComponentDescription
{
    /**
     * @param class-string $class
     * @param 'component'|'pipeline' $kind
     * @param list<string> $templates
     * @param list<class-string> $effects
     */
    public function __construct(
        public string $class,
        public string $kind,
        public string $inputType,
        public string $outputType,
        public bool $noThrow,
        public ?string $file = null,
        public ?int $line = null,
        public array $templates = [],
        public array $effects = [],
    ) {
    }

    /**
     * The class (or interface) described, as `pipe()` would read it named by class.
     *
     * @param string $class its full name (a name found by scanning a project, too)
     * @throws InvalidArgumentException when it names no class or interface, or one without `__invoke()`
     */
    public static function of(string $class): self
    {
        if (!Callables::isClass($class)) {
            throw new InvalidArgumentException(sprintf('describe: %s is no class or interface', $class));
        }
        if (!method_exists($class, '__invoke')) {
            throw new InvalidArgumentException(sprintf('describe: %s has no __invoke()', $class));
        }
        [$file, $line] = Callables::location($class);
        if (Callables::makesAPipeline($class)) {
            [$input, $output, $noThrow] = self::made(Callables::output($class));

            return new self($class, 'pipeline', $input, $output, $noThrow, $file, $line);
        }

        return new self(
            $class,
            'component',
            Callables::input($class),
            Callables::output($class),
            Callables::noThrow($class),
            $file,
            $line,
            Callables::templates($class),
            Callables::effects($class),
        );
    }

    /**
     * What a maker's declared `Pipeline<In, Out, Errors>` says: what it takes, what it gives on
     * both tracks (`Out|Errors`, but BrokenPipe), and whether no BrokenPipe leaves it.
     *
     * @return array{string, string, bool}
     */
    private static function made(string $declared): array
    {
        [, $arguments] = TypeString::generic($declared);
        if (count($arguments) !== 3) {
            return ['mixed', 'mixed', false];
        }
        [$input, $value, $errors] = $arguments;
        $broken = false;
        $parts = [];
        foreach ([...TypeString::split($value), ...TypeString::split($errors)] as $part) {
            // the names are resolved: full, without a leading backslash
            if ($part === BrokenPipe::class) {
                $broken = true;
            } elseif ($part !== 'never' && !in_array($part, $parts, true)) {
                $parts[] = $part;
            }
        }

        return [$input, $parts === [] ? 'never' : implode('|', $parts), !$broken];
    }
}
