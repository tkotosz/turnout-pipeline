<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Observer;

/**
 * @internal Several pipelines on the same input, run in order: their values by name, or the first
 * error.
 */
final readonly class AllStage implements Stage
{
    private StepDescription $description;

    /** @param non-empty-array<string, Stages> $parts by name */
    public function __construct(private array $parts)
    {
        $first = $parts[array_key_first($parts)];
        $this->description = new StepDescription('all', 'all', $first->describe()->inputType, 'array', array_map(static fn (Stages $part) => $part->describe(), $parts));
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
                $result = $part->run($value, $observer);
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
