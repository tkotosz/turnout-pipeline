<?php

declare(strict_types=1);

namespace Pipeline;

use Pipeline\Internal\AllStage;
use Pipeline\Internal\Callables;

/**
 * The parts of a `Construct::all()`: pipelines run on the same input, waiting for the function
 * that combines their values (`into()`). PHPStan knows what they take (TIn), the values they give
 * in order (TValues, a list shape) and their errors (TErr).
 *
 * @template-contravariant TIn
 * @template-covariant TValues of list<mixed>
 * @template-covariant TErr of DomainError
 */
final readonly class AllParts
{
    /** @param non-empty-list<Pipeline<mixed, mixed, DomainError>> $parts */
    public function __construct(private array $parts)
    {
    }

    /**
     * The pipeline giving what the function makes of the parts' values, given in order. It may
     * return a domain error; an exception it throws becomes a BrokenPipe. Typed by the PHPStan
     * extension; the function's parameters are checked against the parts.
     *
     * @param callable $combine one parameter per part, in order
     * @param string|null $name what people read for it (in the viewer), instead of its class or its types
     * @return Pipeline<TIn, mixed, DomainError>
     */
    public function into(callable $combine, ?string $name = null): Pipeline
    {
        $stage = new AllStage($this->parts, $combine, $name);

        /** @var Pipeline<TIn, mixed, DomainError> */
        return Pipeline::ofStage('all into ' . Callables::label($combine), $stage->describe()->input, $stage);
    }
}
