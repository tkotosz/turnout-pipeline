<?php

declare(strict_types=1);

namespace Turnout\Internal;

use Turnout\Description\StepDescription;
use Turnout\DomainError;
use Turnout\Observer;
use Turnout\Pipeline;

/** @internal A pipeline over every item of an iterable, a list of their values out; the first item that ends with an error gives that error. */
final readonly class EachStage implements Stage
{
    private StepDescription $description;

    /** @param Pipeline<mixed, mixed, DomainError> $each */
    public function __construct(private Pipeline $each)
    {
        $item = $each->describe();
        $this->description = new StepDescription('each', 'each', 'iterable<' . $item->inputType . '>', 'list', [$item]);
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $each = $this->each;

        return Call::through($this->description, $value, $observer, static function () use ($each, $value, $observer): mixed {
            if (!is_iterable($value)) {
                throw new \InvalidArgumentException(sprintf('each: expected an iterable, got %s', get_debug_type($value)));
            }
            $values = [];
            foreach ($value as $item) {
                $result = $each->track($item, $observer);
                if ($result instanceof Failed) {
                    return $result;
                }
                $values[] = $result;
            }

            return $values;
        });
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
