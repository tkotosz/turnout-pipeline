<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Closure;
use Turnout\Pipeline\Answer;
use Turnout\Pipeline\Answers;
use Turnout\Pipeline\Effect;

/**
 * @internal The answers of a scope (`Pipeline::answering()`): the first Answer for the effect's
 * class (or a class it extends, an interface it implements) answers it; an effect none is for goes
 * on to the answers around it, the run's, if any.
 */
final readonly class Scoped implements Answers
{
    /** @param list<Answer<*>> $answers */
    public function __construct(private array $answers, private ?Answers $around)
    {
    }

    /**
     * @template T
     * @param Effect<T> $effect
     * @return T|null
     */
    public function answer(Effect $effect): mixed
    {
        foreach ($this->answers as $answer) {
            if ($effect instanceof $answer->effect) {
                /** @var Closure(Effect<T>): (T|null) $call matched by class; Answer::to() checked what it gives */
                $call = $answer->answer;

                return $call($effect);
            }
        }

        return $this->around?->answer($effect);
    }
}
