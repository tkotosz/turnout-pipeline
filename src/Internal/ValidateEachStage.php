<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\BrokenPipe;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/** @internal A pipeline over every item of a list, every item run: their values, or an Invalid holding every item's error. */
final readonly class ValidateEachStage implements Stage
{
    private StepDescription $description;

    /** @param Pipeline<mixed, mixed, DomainError> $each */
    public function __construct(private Pipeline $each)
    {
        $item = $each->describe();
        $this->description = new StepDescription('validateEach', 'validate each', 'list<' . $item->input . '>', 'list', [$item]);
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $each = $this->each;

        return Call::through($this->description, $value, $observer, static function () use ($each, $value, $observer): mixed {
            if (!is_array($value) || !array_is_list($value)) {
                throw new \InvalidArgumentException(sprintf('validateEach: expected a list, got %s', get_debug_type($value)));
            }

            return Collect::run(array_map(static fn (mixed $item): array => [$each, $item], $value), $observer);
        }, fn (\Throwable $e): Failed => new Failed(new BrokenPipe($e, $this->description->label)));
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
