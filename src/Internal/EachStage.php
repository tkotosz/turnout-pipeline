<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\BrokenPipe;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/** @internal A pipeline over every item of a list; the first item that ends with an error gives that error. */
final readonly class EachStage implements Stage
{
    private StepDescription $description;

    /** @param Pipeline<mixed, mixed, DomainError> $each */
    public function __construct(private Pipeline $each)
    {
        $item = $each->describe();
        $this->description = new StepDescription('each', 'each', 'list<' . $item->input . '>', 'list', [$item]);
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $each = $this->each;

        return Call::through($this->description, $value, $observer, static function () use ($each, $value, $observer): mixed {
            if (!is_array($value) || !array_is_list($value)) {
                throw new \InvalidArgumentException(sprintf('each: expected a list, got %s', get_debug_type($value)));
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
        }, fn (\Throwable $e): Failed => new Failed(new BrokenPipe($e, $this->description->label)));
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
