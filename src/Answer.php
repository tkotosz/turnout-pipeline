<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

use Closure;
use Tkotosz\NoThrow\NoThrow;

/**
 * How one kind of effect is answered, for AnswersBy and `Pipeline::answering()`:
 *
 *     Answer::to(ConfirmDeletion::class, fn (ConfirmDeletion $q): ?bool => $terminal->confirm(...))
 *
 * PHPStan checks the function takes that effect and gives its answer's type (or null: not
 * answered). A report's answer is null, or Stop to end the step: `fn (Progress $p): null => ...`.
 *
 * @template TEffect of Effect<*>
 */
final readonly class Answer
{
    /**
     * @param class-string<TEffect> $effect
     * @param Closure(TEffect): mixed $answer
     */
    #[NoThrow]
    private function __construct(public string $effect, public Closure $answer)
    {
    }

    /**
     * @template TOf of Effect<*>
     * @param class-string<TOf> $effect
     * @param Closure(TOf): (template-type<TOf, Effect, 'TAnswer'>|null) $answer
     * @return self<TOf>
     */
    #[NoThrow]
    public static function to(string $effect, Closure $answer): self
    {
        return new self($effect, $answer);
    }
}
