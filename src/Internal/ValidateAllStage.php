<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Observer;

/**
 * @internal Several pipelines on the same input, every one of them run: their values by name when
 * all succeed, or an Invalid holding every part's error by name.
 */
final readonly class ValidateAllStage implements Stage
{
    private StepDescription $description;

    /** @param non-empty-array<string, Stages> $parts by name */
    public function __construct(private array $parts)
    {
        $first = $parts[array_key_first($parts)];
        $this->description = new StepDescription('validateAll', 'validate all', $first->describe()->inputType, 'array', array_map(static fn (Stages $part) => $part->describe(), $parts));
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $parts = $this->parts;

        return Call::through($this->description, $value, $observer, static function () use ($parts, $value, $observer): mixed {
            return Collect::run(array_map(static fn (Stages $part): array => [$part, $value], $parts), $observer);
        });
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
