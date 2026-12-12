<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use InvalidArgumentException;
use Tkotosz\Types\Type;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Observer;

/**
 * @internal A pipeline over every item of an iterable, every item run: a list of their values, or an Invalid
 * holding every item's error by its position.
 */
final readonly class ValidateEachStage implements Construct
{
    private StepDescription $description;

    public function __construct(private Stages $each, ?string $file = null, ?int $line = null)
    {
        $item = $each->describe();
        $this->description = new StepDescription(
            'validateEach',
            'validate each',
            'iterable<' . $item->inputType . '>',
            'list',
            [$item],
            file: $file,
            line: $line,
        );
    }

    public function run(mixed $value, ?Observer $observer, ?Answers $answers): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $each = $this->each;

        return Call::through(
            $this->description,
            $value,
            $observer,
            static function () use ($each, $value, $observer, $answers): mixed {
                if (!is_iterable($value)) {
                    throw new InvalidArgumentException(
                        sprintf('validateEach: expected an iterable, got %s', get_debug_type($value)),
                    );
                }
                // by position, in the order the items come (keys may repeat or not be array keys)
                $runs = [];
                foreach ($value as $item) {
                    $runs[] = [$each, $item];
                }

                return Collect::run($runs, $observer, $answers);
            },
        );
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function name(): string
    {
        return 'validate each ' . $this->each->name;
    }

    public function inputType(): Type
    {
        return Type::iterableOf($this->each->inputType);
    }

    public function resolve(Resolving $resolving): Stage
    {
        return $this->each->unresolved() === []
            ? $this
            : new self($this->each->resolve($resolving), $this->description->file, $this->description->line);
    }

    public function unresolved(): array
    {
        return $this->each->unresolved();
    }
}
