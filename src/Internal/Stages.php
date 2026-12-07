<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\Observer;
use Turnout\Types\Type;

/**
 * @internal A pipeline as it runs: its name, the type it takes, its stages in order. It has no
 * generics: the types are on Pipeline, which holds one of these. A stage running a nested
 * pipeline holds that pipeline's Stages.
 */
final readonly class Stages
{
    /**
     * @param Type<mixed> $inputType
     * @param list<Stage> $stages
     */
    public function __construct(
        public string $name,
        public Type $inputType,
        private array $stages = [],
    ) {
    }

    /** The same stages, and one more at the end. */
    public function with(Stage $stage): self
    {
        return new self($this->name, $this->inputType, [...$this->stages, $stage]);
    }

    /** The same stages under another name. */
    public function named(string $name): self
    {
        return new self($name, $this->inputType, $this->stages);
    }

    /**
     * Runs them in order, the input on the value track (whatever its type): the value they end
     * with, or the domain error they end with as Failed.
     */
    public function run(mixed $input, ?Observer $observer): mixed
    {
        $value = $input;
        foreach ($this->stages as $stage) {
            $value = $stage->run($value, $observer);
        }

        return $value;
    }

    /** What it is: its name, what it takes, its steps and handlers in order. */
    public function describe(): PipelineDescription
    {
        return new PipelineDescription($this->name, $this->inputType->toString(), array_map(static fn (Stage $stage) => $stage->describe(), $this->stages));
    }
}
