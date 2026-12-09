# Steps that yield effects

Some steps need something from whoever runs them while they work: to report how far they are, or
to ask a question whose answer depends on what the step found ("300 users match, delete them?").
Such a step is written as a generator marked `#[Effects]`. It yields **effects**, the run answers
each one, and the answer goes back into the step. What the generator returns is what the step gives:
a value, or a domain error, as any step gives.

The step knows nothing of who answers. A console asks on the terminal, an HTTP endpoint reads the
answer from the request, and a test writes the answers out. The step yields the same effects in
every case.

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\Answer;
use Turnout\Pipeline\AnswersBy;
use Turnout\Pipeline\Ask;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Effects;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Progress;

require 'vendor/autoload.php';

final readonly class Matches
{
    /** @param list<string> $names */
    public function __construct(public array $names)
    {
    }
}

final readonly class Deleted
{
    /** @param list<string> $names */
    public function __construct(public array $names)
    {
    }
}

final readonly class NotConfirmed implements DomainError
{
}

/**
 * "Delete these users?" The answer: yes or no.
 *
 * @implements Effect<bool>
 */
final readonly class ConfirmDeletion implements Effect
{
    /** @param list<string> $names */
    public function __construct(public array $names)
    {
    }
}

final readonly class DeleteMatches
{
    /** @return \Generator<int, ConfirmDeletion|Progress, mixed, Deleted|NotConfirmed> */
    #[Effects]
    public function __invoke(Matches $matches): \Generator
    {
        $confirmed = yield from Ask::for(new ConfirmDeletion($matches->names));
        if ($confirmed !== true) {
            return new NotConfirmed();
        }
        foreach ($matches->names as $i => $name) {
            // … delete $name …
            yield new Progress($i + 1, count($matches->names), 'Deleting');
        }

        return new Deleted($matches->names);
    }
}

$delete = Pipeline::for(Matches::class)->pipe(new DeleteMatches());

$answers = new AnswersBy(
    Answer::to(ConfirmDeletion::class, static fn (ConfirmDeletion $q): bool => count($q->names) < 5),
    Answer::to(Progress::class, static function (Progress $p): null {
        echo "$p->label: $p->done / $p->total\n";

        return null;
    }),
);
$result = $delete->run(new Matches(['ada', 'alan']), null, $answers);
echo $result instanceof Deleted ? 'deleted ' . implode(', ', $result->names) : 'not confirmed', "\n";

echo $delete(new Matches(['ada'])) instanceof NotConfirmed ? 'no answers: not confirmed' : 'deleted', "\n";
```

```text
Deleting: 1 / 2
Deleting: 2 / 2
deleted ada, alan
no answers: not confirmed
```

## The step

- **`#[Effects]`** on its `__invoke()` (or method, or closure) says it is a generator that yields
  effects. The run drives it: each effect is answered, the answer is sent back in, and what the
  generator returns is what the step gives. Steps, actions (`tee()`) and handlers (`pipeError()`)
  may all yield effects.
- **Its type** says what it yields and what it gives: `@return \Generator<int, ConfirmDeletion|Progress,
  mixed, Deleted|NotConfirmed>`. PHPStan reads the step as giving `Deleted`, with `NotConfirmed` on
  the error track, as for any step. The PHPStan extension checks the mark and the type agree.
- **`yield from Ask::for($question)`** asks and gives the answer, typed by the question:
  `ConfirmDeletion` implements `Effect<bool>`, so the answer is `bool|null`.
- **`null` means nobody answered:** no answers were given to the run, none for this question,
  or whoever answers could not (a console with no terminal). The step decides what that means,
  usually its own domain error, which the pipeline's handlers answer as any other.
- **`yield new Progress($done, $total, $label)`** reports how far it is. A report needs no answer.

Without `#[Effects]`, a generator a step returns is a value, a lazy list for `each` for example.
That is why the mark is needed. A step that yields effects but is not marked never runs: its
generator goes on as the value. The library says so wherever it shows, as a `hint` on the
`BrokenPipe`:

- the next step, given the generator, throws a `TypeError`: "it was given a generator: if the step
  before yields effects, mark its `__invoke()` `#[Effects]`";
- an action (`tee()`) giving a generator is a `BrokenPipe` saying it never runs;
- `each`, given the generator, runs its items' pipeline on effects: "`ConfirmDeletion` is an effect,
  given on as a value".

The PHPStan extension reports it before it runs (`turnout.effects`).

## Effects

- **`Effect<TAnswer>`**: what a step yields. An application's own question implements it with the
  type of its answer: `@implements Effect<bool>`, `@implements Effect<string>`. The template is
  invariant: an answer of another type is an error.
- **`Report`**: an effect that only tells, its answer `null`. `Progress` is one; an application
  may have its own (a line of a log written as it comes).
- **`Progress(done, total = null, label = null)`**: how far a step is.

## Answering them

- **`Answers`**: answers a run's effects, given to `run($input, $observer, $answers)`. Effects reach
  nested pipelines and every construct. `$pipeline($input)` runs with none: every answer is `null`.
- **`AnswersBy(Answer ...$answers)`**: the first `Answer` for the effect's class (or a class it
  extends, an interface it implements) answers it; none answers `null`. It keeps the questions it
  was asked, reports left out: `$answers->asked()`.
- **`Answer::to(ConfirmDeletion::class, fn (ConfirmDeletion $q): ?bool => …)`**: how one kind of
  effect is answered. PHPStan checks the function takes that effect and gives the type of its
  answer.
- **An answer that throws** (a terminal gone) is a `BrokenPipe` of the step that asked, even of a
  step marked `#[NoThrow]`: the step did not throw.

## Testing a step that asks

A test gives the answers it wants, with no console or request:
`$delete->run($matches, null, new AnswersBy(Answer::to(ConfirmDeletion::class, fn (ConfirmDeletion $q): bool => false)))`
gives `NotConfirmed`. It checks what was asked with `asked()`, which lists the questions in order:
`[new ConfirmDeletion(['ada'])]`. Running the pipeline with no answers is the case of nobody to
answer.

## In a run's trace

A run kept as a trace ([Pipelines and runs as JSON](json.md)) keeps each question with its answer
(an `asked` event of the step), and the last `Progress` of each step (a `progress` event, written
when the step ends, so a step that failed halfway shows how far it got). Other reports are not
kept: they may hold anything. An answer is masked as a secret when the question's class or the step
is named like one (`AskPassword`). A pipeline's document lists the `effects` each step yields.

An observer that also implements `ObservesEffects` is told about every effect and its answer
([Observing runs](observing.md)).
