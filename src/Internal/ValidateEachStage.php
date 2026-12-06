<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/** @internal A pipeline over every item of a list, every item run: their values, or an Invalid holding every item's error. */
final readonly class ValidateEachStage implements Stage
{
    /** @param Pipeline<mixed, mixed, DomainError> $each */
    public function __construct(private Pipeline $each)
    {
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof DomainError) {
            return $value;
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new \InvalidArgumentException(sprintf('validateEach: expected a list, got %s', get_debug_type($value)));
        }

        return Collect::run(array_map(fn (mixed $item): array => [$this->each, $item], $value), $observer);
    }

    public function describe(): StepDescription
    {
        $each = $this->each->describe();

        return new StepDescription('validateEach', 'validate each', 'list<' . $each->input . '>', 'list', [$each]);
    }
}
