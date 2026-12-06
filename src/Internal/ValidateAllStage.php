<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\BrokenPipe;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/**
 * @internal Several pipelines on the same input, every one of them run: their values combined by a
 * function when all succeed, or an Invalid holding every part's error.
 */
final readonly class ValidateAllStage implements Stage
{
    private StepDescription $description;

    /**
     * @param non-empty-list<Pipeline<mixed, mixed, DomainError>> $parts
     * @param callable $combine
     */
    public function __construct(private array $parts, private mixed $combine, ?string $name = null)
    {
        $this->description = new StepDescription(
            'validateAll',
            Callables::label($combine),
            $parts[0]->describe()->input,
            Callables::output($combine),
            array_map(static fn (Pipeline $part) => $part->describe(), $parts),
            Callables::noThrow($combine),
            $name,
        );
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        [$parts, $combine] = [$this->parts, $this->combine];

        // every part, then the combining function: one stage for the observer, from input to result
        return Call::through($this->description, $value, $observer, static function () use ($parts, $combine, $value, $observer): mixed {
            $values = Collect::run(array_map(static fn (Pipeline $part): array => [$part, $value], $parts), $observer);
            if ($values instanceof Failed) {
                return $values;
            }

            return Failed::ifError($combine(...$values));
        }, $this->description->noThrow ? null : fn (\Throwable $e): Failed => new Failed(new BrokenPipe($e, $this->description->label)));
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
