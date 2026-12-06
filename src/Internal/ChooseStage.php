<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\NoneAccepted;
use Pipeline\NotAccepted;
use Pipeline\Observer;
use Pipeline\Pipeline;

/** @internal The first pipeline that takes the input: one whose guard does not give NotAccepted. */
final readonly class ChooseStage implements Stage
{
    /** @param non-empty-list<Pipeline<mixed, mixed, DomainError>> $choices */
    public function __construct(private array $choices)
    {
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof DomainError) {
            return $value;
        }
        foreach ($this->choices as $choice) {
            $result = $choice->run($value, $observer);
            if (!$result instanceof NotAccepted) {
                return $result;
            }
        }

        return new NoneAccepted();
    }

    public function describe(): StepDescription
    {
        return new StepDescription('choose', 'choose', $this->choices[0]->describe()->input, 'mixed', array_map(static fn (Pipeline $choice) => $choice->describe(), $this->choices));
    }
}
