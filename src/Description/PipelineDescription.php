<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Description;

/**
 * A pipeline, as it describes itself: its name, what it takes, its steps and handlers in order;
 * and, for a pipeline a class made (a class named, or an object, whose `__invoke()` returns it),
 * that class and where its `__invoke()` is written (the file absolute, as PHP knows it).
 */
final readonly class PipelineDescription
{
    /**
     * @param list<StepDescription> $steps
     * @param class-string|null $madeBy
     */
    public function __construct(
        public string $name,
        public string $inputType,
        public array $steps,
        public ?string $madeBy = null,
        public ?string $file = null,
        public ?int $line = null,
    ) {
    }
}
