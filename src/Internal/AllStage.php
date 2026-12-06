<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/**
 * @internal Several pipelines on the same input, their values joined into a class by its
 * constructor's parameter names; the first part that ends with an error gives that error.
 */
final readonly class AllStage implements Stage
{
    /**
     * @param class-string $into
     * @param array<string, Pipeline<mixed, mixed, DomainError>> $parts
     */
    public function __construct(private string $into, private array $parts)
    {
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof DomainError) {
            return $value;
        }
        $values = [];
        foreach ($this->parts as $name => $part) {
            $result = $part->run($value, $observer);
            if ($result instanceof DomainError) {
                return $result;
            }
            $values[$name] = $result;
        }

        return new ($this->into)(...$values);
    }

    public function describe(): StepDescription
    {
        $first = array_values($this->parts)[0] ?? null;

        return new StepDescription('all', 'all into ' . $this->into, $first?->describe()->input ?? 'mixed', $this->into, array_map(static fn (Pipeline $part) => $part->describe(), $this->parts));
    }
}
