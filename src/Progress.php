<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Tkotosz\NoThrow\NoThrow;

/**
 * How far a step is: `yield new Progress($done, $total, 'Saving users')`. A report: its answer is
 * null, or Stop when the step is asked to end (a step that can stop at that point asks for it:
 * `yield from Ask::for(new Progress(...))`). A run's trace keeps the last one of each step, so a
 * step that stopped halfway shows where.
 */
final readonly class Progress implements Report
{
    /**
     * @param int<0, max> $done
     * @param int<0, max>|null $total null when not known
     */
    #[NoThrow]
    public function __construct(public int $done, public ?int $total = null, public ?string $label = null)
    {
    }
}
