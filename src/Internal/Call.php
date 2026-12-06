<?php

declare(strict_types=1);

namespace Pipeline\Internal;

use Pipeline\Description\StepDescription;
use Pipeline\Observer;

/** @internal The one place every step and handler runs through: where the observer is told. */
final class Call
{
    /**
     * @param \Closure(): mixed $call
     * @param \Closure(\Throwable): mixed|null $caught what a thrown exception becomes; null: it goes on
     */
    public static function through(StepDescription $step, mixed $input, ?Observer $observer, \Closure $call, ?\Closure $caught): mixed
    {
        $observer?->started($step, $input);
        try {
            $output = $call();
        } catch (\Throwable $exception) {
            $observer?->failed($step, $exception);
            if ($caught === null) {
                throw $exception;
            }

            return $caught($exception);
        }
        $observer?->gave($step, $output instanceof Failed ? $output->error : $output);

        return $output;
    }
}
