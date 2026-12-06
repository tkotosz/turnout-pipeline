<?php

declare(strict_types=1);

namespace Pipeline;

use Pipeline\Internal\Callables;
use Pipeline\Internal\ValidateAllStage;

/**
 * The parts of a `Construct::validateAll()`: pipelines run on the same input, every one of them,
 * waiting for the function that combines their values (`into()`). Typed as AllParts is.
 *
 * @template-contravariant TIn
 * @template-covariant TValues of list<mixed>
 * @template-covariant TErr of DomainError
 */
final readonly class ValidateAllParts
{
    /** @param non-empty-list<Pipeline<mixed, mixed, DomainError>> $parts */
    public function __construct(private array $parts)
    {
    }

    /**
     * The pipeline giving what the function makes of the parts' values when every part succeeds,
     * or an Invalid holding every part's error. Typed by the PHPStan extension; the function's
     * parameters are checked against the parts.
     *
     * @param callable $combine one parameter per part, in order
     * @param string|null $name what people read for it (in the viewer), instead of its class or its types
     * @return Pipeline<TIn, mixed, DomainError>
     */
    public function into(callable $combine, ?string $name = null): Pipeline
    {
        $stage = new ValidateAllStage($this->parts, $combine, $name);

        /** @var Pipeline<TIn, mixed, DomainError> */
        return Pipeline::ofStage('validate all into ' . Callables::label($combine), $stage->describe()->input, $stage);
    }
}
