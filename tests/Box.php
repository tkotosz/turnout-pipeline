<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

/** @template-covariant T */
final readonly class Box
{
    /** @param T $content */
    public function __construct(public mixed $content)
    {
    }
}
