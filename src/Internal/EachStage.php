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
 * @internal A pipeline over every item of an iterable, a list of their values out; the first item that ends
 * with an error gives that error.
 */
final readonly class EachStage implements Construct
{
    private StepDescription $description;

    public function __construct(private Stages $each, ?string $file = null, ?int $line = null)
    {
        $item = $each->describe();
        $this->description = new StepDescription(
            'each',
            'each',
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
                        sprintf('each: expected an iterable, got %s', get_debug_type($value)),
                    );
                }
                $values = [];
                foreach ($value as $item) {
                    $result = $each->run($item, $observer, $answers);
                    if ($result instanceof Failed) {
                        return $result;
                    }
                    $values[] = $result;
                }

                return $values;
            },
        );
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function name(): string
    {
        return 'each ' . $this->each->name;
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
