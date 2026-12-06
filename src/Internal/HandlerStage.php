<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\Description\StepDescription;
use Pipeline\DomainError;
use Pipeline\Observer;

/**
 * @internal A handler on the error track: it takes the errors its parameter names; a value and
 * the other errors pass by. What it returns goes on: a value back on the value track, an error
 * on the error track. An exception it throws is not caught.
 */
final readonly class HandlerStage implements Stage
{
    private StepDescription $description;

    /** @var list<string> */
    private array $accepts;

    /** @param callable(DomainError): mixed $handler */
    public function __construct(private mixed $handler)
    {
        $this->description = new StepDescription('handler', Callables::label($handler), Callables::input($handler), Callables::output($handler));
        $this->accepts = Callables::accepts($handler);
    }

    public function run(mixed $value, ?Observer $observer): mixed
    {
        if (!$value instanceof DomainError || !$this->takes($value)) {
            return $value;
        }
        $handler = $this->handler;

        return Call::through($this->description, $value, $observer, static fn (): mixed => $handler($value), null);
    }

    private function takes(DomainError $error): bool
    {
        if ($this->accepts === []) {
            return true;
        }
        foreach ($this->accepts as $class) {
            if ($error instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public function describe(): StepDescription
    {
        return $this->description;
    }
}
