<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/** @internal A pipeline over every item of a list; the first item that ends with an error gives that error. */
final readonly class EachStage implements Stage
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
            throw new \InvalidArgumentException(sprintf('each: expected a list, got %s', get_debug_type($value)));
        }
        $values = [];
        foreach ($value as $item) {
            $result = $this->each->run($item, $observer);
            if ($result instanceof DomainError) {
                return $result;
            }
            $values[] = $result;
        }

        return $values;
    }

    public function describe(): StepDescription
    {
        $each = $this->each->describe();

        return new StepDescription('each', 'each', 'list<' . $each->input . '>', 'list', [$each]);
    }
}
