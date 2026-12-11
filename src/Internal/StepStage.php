<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Answers;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Observer;

/** @internal A step on the value track: an error passes by; an exception becomes a BrokenPipe. */
final readonly class StepStage implements Stage
{
    private StepDescription $description;

    private bool $marked;

    /**
     * @param (callable(mixed): mixed)|Stages $step a callable, or a nested pipeline's stages
     * @param class-string|null $madeBy the class that made the nested pipeline, if one did
     */
    public function __construct(private mixed $step, private ?string $name = null, ?string $madeBy = null)
    {
        $this->description = $step instanceof Stages
            ? new StepDescription(
                'pipeline',
                $madeBy ?? $step->describe()->name,
                $step->describe()->inputType,
                'mixed',
                [$step->describe()],
                false,
                $name,
                ...Callables::madeAt($madeBy),
            )
            : new StepDescription(
                'step',
                Callables::label($step),
                Callables::input($step),
                Callables::output($step),
                [],
                Callables::noThrow($step),
                $name ?? Callables::name($step),
                ...Callables::location($step),
                templates: Callables::templates($step),
                effects: Callables::effects($step),
            );
        $this->marked = !$step instanceof Stages && Callables::marked($step);
    }

    public function run(mixed $value, ?Observer $observer, ?Answers $answers): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $step = $this->step;
        // what it gives is sorted by type, a nested pipeline's too: a domain error goes on the error track
        $description = $this->description;
        $call = match (true) {
            $step instanceof Stages => static fn (): mixed => Failed::ifError($step->run($value, $observer, $answers)),
            $this->marked => static fn (): mixed => Failed::ifError(
                Driven::run($step($value), $description, $observer, $answers),
            ),
            default => static fn (): mixed => Failed::ifError($step($value)),
        };

        return Call::through($this->description, $value, $observer, $call);
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function resolve(Resolving $resolving): Stage
    {
        return $this->step instanceof Stages && $this->step->unresolved() !== []
            ? new self($this->step->resolve($resolving), $this->name)
            : $this;
    }

    public function unresolved(): array
    {
        return $this->step instanceof Stages ? $this->step->unresolved() : [];
    }
}
