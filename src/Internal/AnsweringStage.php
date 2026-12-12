<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use LogicException;
use Tkotosz\Types\Type;
use Turnout\Pipeline\Answer;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Observer;

/**
 * @internal A pipeline run with answers made from its input: the questions its steps ask are
 * answered by those first, and what they do not answer goes on to the answers of the run.
 */
final readonly class AnsweringStage implements Construct
{
    private StepDescription $description;

    /**
     * @param callable|class-string $answers what makes the answers from the input (a class named:
     *                                       made when the pipeline is resolved)
     * @param string $label the answers' label, kept once a class named is resolved
     */
    public function __construct(
        private Stages $pipeline,
        private mixed $answers,
        ?string $label = null,
        ?string $file = null,
        ?int $line = null,
    ) {
        $inside = $pipeline->describe();
        $this->description = new StepDescription(
            'answering',
            'answering',
            $inside->inputType,
            'mixed',
            [$inside],
            file: $file,
            line: $line,
            answers: $label ?? Callables::label($answers),
        );
    }

    public function run(mixed $value, ?Observer $observer, ?Answers $answers): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $pipeline = $this->pipeline;
        $make = $this->answers;
        if (!is_callable($make)) {
            throw new LogicException(sprintf('%s is named by class: resolve() the pipeline first', $make));
        }

        return Call::through(
            $this->description,
            $value,
            $observer,
            static function () use ($pipeline, $make, $value, $observer, $answers): mixed {
                $made = $make($value);
                if (!is_array($made) || !array_is_list($made) || !self::onlyAnswers($made)) {
                    throw new LogicException(sprintf(
                        'answering: %s gave %s, not a list of Answer',
                        ClassName::short(Callables::label($make)),
                        get_debug_type($made),
                    ));
                }

                return $pipeline->run($value, $observer, new Scoped($made, $answers));
            },
        );
    }

    /**
     * @param list<mixed> $made
     * @phpstan-assert-if-true list<Answer<*>> $made
     */
    private static function onlyAnswers(array $made): bool
    {
        foreach ($made as $answer) {
            if (!$answer instanceof Answer) {
                return false;
            }
        }

        return true;
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function name(): string
    {
        return $this->pipeline->name;
    }

    public function inputType(): Type
    {
        return $this->pipeline->inputType;
    }

    public function resolve(Resolving $resolving): Stage
    {
        if ($this->unresolved() === []) {
            return $this;
        }

        return new self(
            $this->pipeline->resolve($resolving),
            is_string($this->answers) && Callables::isClass($this->answers)
                ? $resolving->callable($this->answers)
                : $this->answers,
            $this->description->answers,
            $this->description->file,
            $this->description->line,
        );
    }

    public function unresolved(): array
    {
        $own = is_string($this->answers) && Callables::isClass($this->answers) ? [$this->answers] : [];

        return array_values(array_unique([...$own, ...$this->pipeline->unresolved()]));
    }
}
