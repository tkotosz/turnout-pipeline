<?php

declare(strict_types=1);

namespace Turnout\Internal;

use Turnout\Description\StepDescription;
use Turnout\DomainError;
use Turnout\Observer;
use Turnout\Pipeline;

/** @internal A pipeline over every item of an iterable, every item run: a list of their values, or an Invalid holding every item's error by its position. */
final readonly class ValidateEachStage implements Stage
{
    private StepDescription $description;

    /** @param Pipeline<mixed, mixed, DomainError> $each */
    public function __construct(private Pipeline $each)
    {
        $item = $each->describe();
        $this->description = new StepDescription('validateEach', 'validate each', 'iterable<' . $item->inputType . '>', 'list', [$item]);
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $each = $this->each;

        return Call::through($this->description, $value, $observer, static function () use ($each, $value, $observer): mixed {
            if (!is_iterable($value)) {
                throw new \InvalidArgumentException(sprintf('validateEach: expected an iterable, got %s', get_debug_type($value)));
            }
            // by position, in the order the items come (keys may repeat or not be array keys)
            $runs = [];
            foreach ($value as $item) {
                $runs[] = [$each, $item];
            }

            return Collect::run($runs, $observer);
        });
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
