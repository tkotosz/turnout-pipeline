<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Closure;

/**
 * Answers made of Answer: the first for the effect's class (or a class it extends, an interface it
 * implements) answers it; none, null. It keeps the questions it was asked (reports left out), for
 * tests: `$answers->asked()`.
 */
final class AnswersBy implements Answers
{
    /** @var list<Answer<*>> */
    private readonly array $answers;

    /** @var list<Effect<*>> */
    private array $asked = [];

    /** @param Answer<*> ...$answers */
    public function __construct(Answer ...$answers)
    {
        $this->answers = array_values($answers);
    }

    /**
     * @template T
     * @param Effect<T> $effect
     * @return T|null
     */
    public function answer(Effect $effect): mixed
    {
        if (!$effect instanceof Report) {
            $this->asked[] = $effect;
        }
        foreach ($this->answers as $answer) {
            if ($effect instanceof $answer->effect) {
                /** @var Closure(Effect<T>): (T|null) $call matched by class; Answer::to() checked what it gives */
                $call = $answer->answer;

                return $call($effect);
            }
        }

        return null;
    }

    /**
     * The questions asked so far, in order (reports left out).
     *
     * @return list<Effect<*>>
     */
    public function asked(): array
    {
        return $this->asked;
    }
}
