<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Description;

/** A pipeline, as it describes itself: its name, what it takes, its steps and handlers in order. */
final readonly class PipelineDescription
{
    /** @param list<StepDescription> $steps */
    public function __construct(
        public string $name,
        public string $inputType,
        public array $steps,
    ) {
    }
}
