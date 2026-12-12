<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use LogicException;
use Turnout\Pipeline\Answers;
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
            ? new StepDescription(
                $kind === 'step' ? 'pipeline' : $kind,
                $class,
                'mixed',
                'mixed',
                [Stages::madeBy($class)->describe()],
                false,
                $name,
                ...Callables::location($class),
            )
            : new StepDescription(
                $kind,
                Callables::label($class),
                Callables::input($class),
                Callables::output($class),
                [],
                Callables::noThrow($class),
                $name,
                ...Callables::location($class),
                templates: Callables::templates($class),
                effects: Callables::effects($class),
            );
    }

    public function run(mixed $value, ?Observer $observer, ?Answers $answers): never
    {
        throw new LogicException(sprintf('%s is named by class: resolve() the pipeline first', $this->class));
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function resolve(Resolving $resolving): Stage
    {
        $given = $this->maker ? $resolving->made($this->class) : $resolving->callable($this->class);
        $madeBy = $this->maker ? $this->class : null;

        return match ($this->kind) {
            'step' => new StepStage($given, $this->name, $madeBy),
            'tee' => new TeeStage($given, $this->name, $madeBy),
            'handler' => new HandlerStage($given, $this->name, $madeBy),
        };
    }

    public function unresolved(): array
    {
        return [$this->class];
    }
}
