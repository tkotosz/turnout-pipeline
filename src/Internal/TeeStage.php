<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Answers;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Observer;

/**
 * @internal A dead-end action on the value track: the value goes on unchanged, unless the action
 * returns a domain error (which goes on instead) or throws (a BrokenPipe). The action is a
 * callable, or a pipeline: nested, as a step's is (described, observed, what it ends with sorted
 * by type).
 */
final readonly class TeeStage implements Stage
{
    private StepDescription $description;

    private bool $marked;

    /**
     * @param (callable(mixed): mixed)|Stages $action a callable, or a pipeline's stages
     * @param class-string|null $madeBy the class that made the pipeline, if one did
     */
    public function __construct(private mixed $action, private ?string $name = null, ?string $madeBy = null)
    {
        $this->marked = !$action instanceof Stages && Callables::marked($action);
        if ($action instanceof Stages) {
            $pipeline = $action->describe();
            $this->description = new StepDescription(
                'tee',
                $madeBy ?? $pipeline->name,
                $pipeline->inputType,
                'mixed',
                [$pipeline],
                false,
                $name,
                ...Callables::madeAt($madeBy),
            );
        } else {
            $this->description = new StepDescription(
                'tee',
                Callables::label($action),
                Callables::input($action),
                Callables::output($action),
                [],
                Callables::noThrow($action),
                $name ?? Callables::name($action),
                ...Callables::location($action),
                templates: Callables::templates($action),
                effects: Callables::effects($action),
            );
        }
    }

    public function run(mixed $value, ?Observer $observer, ?Answers $answers): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $action = $this->action;
        // what it gives is sorted by type, a pipeline's too: a domain error goes on the error track
        $description = $this->description;
        $call = match (true) {
            $action instanceof Stages => static fn (): mixed => Failed::ifError(
                $action->run($value, $observer, $answers),
            ),
            $this->marked => static fn (): mixed => Failed::ifError(
                Driven::run($action($value), $description, $observer, $answers),
            ),
            // an action's generator that never runs is a mistake: one yielding effects is marked
            default => static fn (): mixed => Failed::ifError(Driven::unmarked($action($value), $description)),
        };
        $result = Call::through($this->description, $value, $observer, $call);

        // the value goes on, unless the action gave a domain error or threw
        return $result instanceof Failed ? $result : $value;
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function resolve(Resolving $resolving): Stage
    {
        return $this->action instanceof Stages && $this->action->unresolved() !== []
            ? new self($this->action->resolve($resolving), $this->name)
            : $this;
    }

    public function unresolved(): array
    {
        return $this->action instanceof Stages ? $this->action->unresolved() : [];
    }
}
