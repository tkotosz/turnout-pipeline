<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\BrokenPipe;
use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;
use Pipeline\Pipeline;

/**
 * @internal Several pipelines on the same input, in order; their values combined by a function.
 * The first part that ends with an error gives that error, and the parts after it do not run.
 */
final readonly class AllStage implements Stage
{
    private StepDescription $description;

    /**
     * @param non-empty-list<Pipeline<mixed, mixed, DomainError>> $parts
     * @param callable $combine
     */
    public function __construct(private array $parts, private mixed $combine, ?string $name = null)
    {
        $this->description = new StepDescription(
            'all',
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
        $values = [];
        foreach ($this->parts as $part) {
            $result = $part->track($value, $observer);
            if ($result instanceof Failed) {
                return $result;
            }
            $values[] = $result;
        }
        $combine = $this->combine;

        return Call::through($this->description, $values, $observer, static fn (): mixed => Failed::ifError($combine(...$values)), $this->description->noThrow ? null : fn (\Throwable $e): Failed => new Failed(new BrokenPipe($e, $this->description->label)));
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
