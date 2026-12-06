<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\BrokenPipe;
use Pipeline\DomainError;
use Pipeline\Invalid;
use Pipeline\Observer;
use Pipeline\Pipeline;

/** @internal Running pipelines and collecting every error instead of stopping at the first. */
final class Collect
{
    /**
     * Runs each pipeline on its input (all of them, whatever fails), and gives their values by
     * position, or (as Failed) an Invalid holding every domain error by position, or the first
     * BrokenPipe.
     *
     * @param list<array{Pipeline<mixed, mixed, DomainError>, mixed}> $runs each pipeline with its input
     * @return list<mixed>|Failed
     */
    public static function run(array $runs, ?Observer $observer): array|Failed
    {
        $values = [];
        $errors = [];
        foreach ($runs as $position => [$pipeline, $input]) {
            $result = $pipeline->track($input, $observer);
            if ($result instanceof Failed && $result->error instanceof BrokenPipe) {
                return $result;
            }
            if ($result instanceof Failed) {
                $errors[$position] = $result->error;
                continue;
            }
            $values[] = $result;
        }

        return $errors === [] ? $values : new Failed(new Invalid($errors));
    }
}
