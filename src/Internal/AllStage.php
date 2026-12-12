<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Tkotosz\Types\Type;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Observer;

/**
 * @internal Several pipelines on the same input, run in order: their values by name, or the first
 * error.
 */
final readonly class AllStage implements Construct
{
    private StepDescription $description;

    /**
     * @param non-empty-array<string, Stages> $parts by name
     * @param class-string|null $into the class their values are made into, by name; null: the values by name
     */
    public function __construct(
        private array $parts,
        private ?string $into = null,
        ?string $file = null,
        ?int $line = null,
    ) {
        $first = $parts[array_key_first($parts)];
        $this->description = new StepDescription(
            'all',
            'all',
            $first->describe()->inputType,
            $into ?? 'array',
            array_map(static fn (Stages $part) => $part->describe(), $parts),
            file: $file,
            line: $line,
        );
    }

    public function run(mixed $value, ?Observer $observer, ?Answers $answers): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $parts = $this->parts;
        $into = $this->into;

        return Call::through(
            $this->description,
            $value,
            $observer,
            static function () use ($parts, $into, $value, $observer, $answers): mixed {
                $values = [];
                foreach ($parts as $name => $part) {
                    $result = $part->run($value, $observer, $answers);
                    if ($result instanceof Failed) {
                        return $result;
                    }
                    $values[$name] = $result;
                }

                return $into === null ? $values : new $into(...$values);
            },
        );
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function name(): string
    {
        return 'all';
    }

    public function inputType(): Type
    {
        return $this->parts[array_key_first($this->parts)]->inputType;
    }

    public function resolve(Resolving $resolving): Stage
    {
        return $this->unresolved() === []
            ? $this
            : new self(
                array_map(static fn (Stages $stages): Stages => $stages->resolve($resolving), $this->parts),
                $this->into,
                $this->description->file,
                $this->description->line,
            );
    }

    public function unresolved(): array
    {
        return Stages::together(array_values(array_map(
            static fn (Stages $stages): array => $stages->unresolved(),
            $this->parts,
        )));
    }
}
