<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Description;

/**
 * A step, a handler or a construct of a pipeline: what it is (`label`: its class, its function,
 * or a closure with its file and line), what it takes and gives (types as written), and the
 * pipelines it holds (a nested pipeline, the choices of a choose, the parts of an all by name,
 * the pipeline of an each), whether it is marked NoThrow (a step, a tee, a handler), and the
 * name it was given, if any (`pipe($fn, 'Check the stock')`): what people read instead of its
 * class or its types. Where it is written: the file (absolute, as PHP knows it) and the line of
 * its `__invoke()`, method, function or closure; a pipeline a class makes, that class's
 * `__invoke()`; none for a pipeline given as an object, or a construct. Its `templates`: the
 * template types its PHPDoc declares (`@template T`), which its types as written may use. Its
 * `effects`: for a step, tee or handler marked #[Effects], the effects it yields, by class (its
 * `outputType` is then what its generator returns).
 */
final readonly class StepDescription
{
    /**
     * @param 'step'|'tee'|'handler'|'pipeline'|'choose'|'all'|'each'|'validateAll'|'validateEach'|'answering' $kind
     * @param array<int|string, PipelineDescription> $holds
     * @param list<string> $templates
     * @param list<class-string> $effects
     * @param string|null $answers `answering`: what makes its answers (a class, a function, a closure)
     */
    public function __construct(
        public string $kind,
        public string $label,
        public string $inputType,
        public string $outputType,
        public array $holds = [],
        public bool $noThrow = false,
        public ?string $name = null,
        public ?string $file = null,
        public ?int $line = null,
        public array $templates = [],
        public array $effects = [],
        public ?string $answers = null,
    ) {
    }
}
