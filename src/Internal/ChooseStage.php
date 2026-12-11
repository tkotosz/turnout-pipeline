<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Tkotosz\Types\Type;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Observer;

/** @internal The first pipeline that takes the input: one whose guard does not give NotAccepted. */
final readonly class ChooseStage implements Construct
{
    private StepDescription $description;

    /** @param non-empty-list<Stages> $choices */
    public function __construct(private array $choices, ?string $file = null, ?int $line = null)
    {
        $this->description = new StepDescription(
            'choose',
            'choose',
            $choices[0]->describe()->inputType,
            'mixed',
            array_map(static fn (Stages $choice) => $choice->describe(), $choices),
            file: $file,
            line: $line,
        );
    }

    public function run(mixed $value, ?Observer $observer, ?Answers $answers): mixed
    {
        if ($value instanceof Failed) {
            return $value;
        }
        $choices = $this->choices;

        return Call::through(
            $this->description,
            $value,
            $observer,
            static function () use ($choices, $value, $observer, $answers): mixed {
                $declined = [];
                foreach ($choices as $choice) {
                    $result = $choice->run($value, $observer, $answers);
                    if (!$result instanceof Failed || !$result->error instanceof NotAccepted) {
                        return $result;
                    }
                    $declined[] = $result->error;
                }

                return new Failed(new NoneAccepted($declined));
            },
        );
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }

    public function name(): string
    {
        return 'choose';
    }

    public function inputType(): Type
    {
        return $this->choices[0]->inputType;
    }

    public function resolve(Resolving $resolving): Stage
    {
        return $this->unresolved() === []
            ? $this
            : new self(
                array_map(static fn (Stages $stages): Stages => $stages->resolve($resolving), $this->choices),
                $this->description->file,
                $this->description->line,
            );
    }

    public function unresolved(): array
    {
        return Stages::together(array_map(static fn (Stages $stages): array => $stages->unresolved(), $this->choices));
    }
}
