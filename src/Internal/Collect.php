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
     * position, or an Invalid holding every domain error by position, or the first BrokenPipe.
     *
     * @param list<array{Pipeline<mixed, mixed, DomainError>, mixed}> $runs each pipeline with its input
     * @return list<mixed>|Invalid<DomainError>|BrokenPipe
     */
    public static function run(array $runs, ?Observer $observer): array|Invalid|BrokenPipe
    {
        $values = [];
        $errors = [];
        foreach ($runs as $position => [$pipeline, $input]) {
            $result = $pipeline->run($input, $observer);
            if ($result instanceof BrokenPipe) {
                return $result;
            }
            if ($result instanceof DomainError) {
                $errors[$position] = $result;
                continue;
            }
            $values[] = $result;
        }

        return $errors === [] ? $values : new Invalid($errors);
    }
}
