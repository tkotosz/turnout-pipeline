<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/**
 * @internal Several pipelines on the same input, run in order: their values by name, or the first
 * error.
 */
final readonly class AllStage implements Stage
{
    private StepDescription $description;

    /** @param non-empty-array<string, Pipeline<mixed, mixed, DomainError>> $parts by name */
    public function __construct(private array $parts)
    {
        $first = $parts[array_key_first($parts)];
        $this->description = new StepDescription('all', 'all', $first->describe()->input, 'array', array_map(static fn (Pipeline $part) => $part->describe(), $parts));
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $parts = $this->parts;

        return Call::through($this->description, $value, $observer, static function () use ($parts, $value, $observer): mixed {
            $values = [];
            foreach ($parts as $name => $part) {
                $result = $part->track($value, $observer);
                if ($result instanceof Failed) {
                    return $result;
                }
                $values[$name] = $result;
            }

            return $values;
        });
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
