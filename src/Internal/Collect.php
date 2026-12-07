<?php

declare(strict_types=1);

namespace Turnout\Internal;

use Turnout\BrokenPipe;
use Turnout\DomainError;
use Turnout\Invalid;
use Turnout\Observer;

/** @internal Running pipelines and collecting every error instead of stopping at the first. */
final class Collect
{
    /**
     * Runs each pipeline on its input (all of them, whatever fails), and gives their values by
     * key (a part's name, an item's position), or (as Failed) an Invalid holding every domain
     * error by key, or the first
     * BrokenPipe.
     *
     * @param array<array-key, array{Stages, mixed}> $runs each pipeline's stages with its input, by key
     * @return array<array-key, mixed>|Failed
     */
    public static function run(array $runs, ?Observer $observer): array|Failed
    {
        $values = [];
        $errors = [];
        foreach ($runs as $key => [$pipeline, $input]) {
            $result = $pipeline->run($input, $observer);
            if ($result instanceof Failed && $result->error instanceof BrokenPipe) {
                return $result;
            }
            if ($result instanceof Failed) {
                $errors[$key] = $result->error;
                continue;
            }
            $values[$key] = $result;
        }

        return $errors === [] ? $values : new Failed(new Invalid($errors));
    }
}
