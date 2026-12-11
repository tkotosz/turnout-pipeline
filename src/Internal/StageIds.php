<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Turnout\Pipeline\Description\StepDescription;

/**
 * @internal A stage's id: its position, from the pipeline's first stage down. A stage of the
 * pipeline itself is its index (`3`); a stage inside a pipeline a stage holds is the holder's id,
 * the held pipeline's key (`0` for the one pipeline of a nested step, a tee, a handler or an
 * each; a choice's index; a part's name) and its index there (`2.1.0`, `4.user.1`). The export
 * gives these ids, and the recorder finds them again while the pipeline runs, so a trace's events
 * name the stages of the export.
 */
final class StageIds
{
    private const array CONSTRUCTS = ['choose', 'all', 'validateAll', 'each', 'validateEach', 'answering'];

    public static function top(int $index): string
    {
        return (string) $index;
    }

    /**
     * Where the stages of a held pipeline are: the holder's id and the pipeline's key there (`2.1`),
     * URL-encoded, its dots too (`a.b` → `a%2Eb`): a dot only ever separates.
     */
    public static function held(string $holder, int|string $key): string
    {
        return $holder . '.' . str_replace('.', '%2E', rawurlencode((string) $key));
    }

    /** A stage inside a held pipeline: where its stages are, and its index (`2.1.0`). */
    public static function inside(string $held, int $index): string
    {
        return $held . '.' . $index;
    }

    /**
     * The construct a step only wraps: a construct used as a step (`->pipe(Pipeline::choose(…))`)
     * is a pipeline of that one construct. It is shown as the construct itself, under the step's
     * id; the wrapping pipeline has no stage of its own.
     */
    public static function constructUsedAsStep(StepDescription $step): ?StepDescription
    {
        if ($step->kind !== 'pipeline') {
            return null;
        }
        $nested = $step->holds[0] ?? null;
        $only = $nested !== null && count($nested->steps) === 1 ? $nested->steps[0] : null;

        return $only !== null && in_array($only->kind, self::CONSTRUCTS, true) ? $only : null;
    }
}
