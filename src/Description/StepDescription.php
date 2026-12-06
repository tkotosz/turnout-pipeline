<?php

declare(strict_types=1);

namespace Pipeline\Description;

/**
 * A step, a handler or a construct of a pipeline: what it is (`label`: its class, its function,
 * or a closure with its file and line), what it takes and gives (types as written), and the
 * pipelines it holds (a nested pipeline, the choices of a choose, the parts of an all by name,
 * the pipeline of an each), and whether it is marked NoThrow (a step, a tee, a handler, the
 * combining function of an all).
 */
final readonly class StepDescription
{
    /**
     * @param 'step'|'tee'|'handler'|'pipeline'|'choose'|'all'|'each'|'validateAll'|'validateEach' $kind
     * @param array<int|string, PipelineDescription> $holds
     */
    public function __construct(
        public string $kind,
        public string $label,
        public string $input,
        public string $output,
        public array $holds = [],
        public bool $noThrow = false,
    ) {
    }
}
