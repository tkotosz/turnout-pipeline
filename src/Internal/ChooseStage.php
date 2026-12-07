<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Observer;

/** @internal The first pipeline that takes the input: one whose guard does not give NotAccepted. */
final readonly class ChooseStage implements Stage
{
    private StepDescription $description;

    /** @param non-empty-list<Stages> $choices */
    public function __construct(private array $choices)
    {
        $this->description = new StepDescription('choose', 'choose', $choices[0]->describe()->inputType, 'mixed', array_map(static fn (Stages $choice) => $choice->describe(), $choices));
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $choices = $this->choices;

        return Call::through($this->description, $value, $observer, static function () use ($choices, $value, $observer): mixed {
            foreach ($choices as $choice) {
                $result = $choice->run($value, $observer);
                if (!$result instanceof Failed || !$result->error instanceof NotAccepted) {
                    return $result;
                }
            }

            return new Failed(new NoneAccepted());
        });
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
