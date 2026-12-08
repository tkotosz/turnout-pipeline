<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Observer;

/**
 * @internal A step, an action or a handler named by class: the object (or, for a class that makes
 * a pipeline, that pipeline) comes when the pipeline is resolved. It is described from its class;
 * it never runs (an unresolved pipeline does not).
 */
final readonly class NamedStage implements Stage
{
    private StepDescription $description;

    private bool $maker;

    /**
     * @param 'step'|'tee'|'handler' $kind
     * @param class-string $class a class with __invoke()
     */
    public function __construct(private string $kind, private string $class, private ?string $name = null)
    {
        $this->maker = Callables::makesAPipeline($class);
        $this->description = $this->maker
            ? new StepDescription($kind === 'step' ? 'pipeline' : $kind, ClassName::short($class), 'mixed', 'mixed', [Stages::madeBy($class)->describe()], false, $name)
            : new StepDescription($kind, Callables::label($class), Callables::input($class), Callables::output($class), [], Callables::noThrow($class), $name);
    }

    public function run(mixed $value, ?Observer $observer): never
    {
        throw new \LogicException(sprintf('%s is named by class: resolve() the pipeline first', $this->class));
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function resolve(Resolving $resolving): Stage
    {
        $given = $this->maker ? $resolving->made($this->class) : $resolving->callable($this->class);

        return match ($this->kind) {
            'step' => new StepStage($given, $this->name),
            'tee' => new TeeStage($given, $this->name),
            'handler' => new HandlerStage($given, $this->name),
        };
    }

    public function unresolved(): array
    {
        return [$this->class];
    }
}
