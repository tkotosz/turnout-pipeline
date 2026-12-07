# Concepts

## Two tracks

A pipeline is a railway with two tracks. The **value track** carries the value from step to step.
The **error track** carries the domain error a step gave, past the steps after it, to the first
**error handler** that takes it, or out of the pipeline. Every step and handler sits on both
tracks: it reads one, and may switch to the other.

```text
 Request ──[ Route ]── Request ──[ ParseUser ]── User ──[ SaveUser ]── User ──▶ value
              ╲ NotAccepted        ╲ InvalidRequest        ╲ UserAlreadyExists
 ──────────────●────────────────────●───────────────────────●──[ handler ]────▶ errors
```

## A step

Any callable taking one value: a closure, an invokable object, a first-class callable, or another
pipeline. Its **return type** says what it gives: the next value, and the domain errors it can
end with (`User|UserAlreadyExists`). PHPStan reads that type to know the pipeline's value and
errors after the step. Write the return type: a step without one is typed `mixed`.

### Naming a step

A step is shown (in the [viewer](viewer.md), in a description) by its class, or, for a closure,
by its types (`Order → Order|EmptyOrder`). Give it a name people read as the second argument of
`pipe()`, `tee()` or `pipeError()`; where it is written stays in its description.

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Order
{
    public function __construct(public int $quantity)
    {
    }
}

$checkout = Pipeline::for(Order::class)
    ->pipe(static fn (Order $o): int => $o->quantity * 250, 'Price the order')
    ->pipe(static fn (int $cents): string => sprintf('%.2f', $cents / 100));

foreach ($checkout->describe()->steps as $step) {
    echo $step->name ?? 'no name', ' (', preg_replace('/ at .*$/', ' at …', $step->label), ")\n";
}
```

```text
Price the order (closure at …)
no name (closure at …)
```

## A domain error

An object implementing `Turnout\Pipeline\DomainError`: something that can go wrong and is part of the
domain (an invalid email, a user that exists already, a route that does not match). It is
**returned, never thrown**: no stack trace is built, it is an ordinary value with the fields the
handler needs, and PHPStan knows every one a pipeline can end with.

## An error handler

Added with `pipeError()`. It takes the errors its parameter names (a class, or a union), and
returns a value (the pipeline recovered: back on the value track) or another domain error.
Errors it does not name pass by it, to the handlers after it. A handler only sees the errors of
the steps before it.

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Word
{
    public function __construct(public string $value)
    {
    }
}

final readonly class TooShort implements DomainError
{
}

final readonly class TooLong implements DomainError
{
}

$check = Pipeline::for(Word::class)
    ->pipe(static fn (Word $w): string|TooShort|TooLong => match (true) {
        strlen($w->value) < 3 => new TooShort(),
        strlen($w->value) > 8 => new TooLong(),
        default => $w->value,
    })
    ->pipeError(static fn (TooShort $e): string => 'too short');      // takes TooShort only

foreach (['hi', 'hello', 'extraordinary'] as $word) {
    $result = $check(new Word($word));
    echo is_string($result) ? $result : 'still an error: TooLong', "\n";
}
```

```text
too short
hello
still an error: TooLong
```

## BrokenPipe

What an **exception** becomes: a domain error holding the exception (`$e->exception`), where it
was thrown (`$e->step`: the class, the function, or the closure's file and line) and the step's
name if it was given one (`$e->name`), on the error track like any other. So a step that throws does not
crash the run: a handler taking `BrokenPipe` answers it (an HTTP 500, a log line). Code marked
`#[NoThrow]`, which PHPStan checks does not throw, gives none. See [Exceptions](exceptions.md).

## A pipeline's three types

`Pipeline<TIn, TOut, TErr>`:

- `TIn`: what it takes (the class or the `Type` given to `Pipeline::for()`);
- `TOut`: the value it gives;
- `TErr`: every domain error it can end with (a union).

They change as the pipeline is built: a step replaces `TOut` and adds its errors to `TErr`; a
handler removes the errors it takes from `TErr` and adds what it recovers to `TOut`. The
[PHPStan extension](phpstan.md) works them out.

## never

A pipeline that can end with no error is `Pipeline<TIn, TOut, never>`. Declaring the pipeline at
the edge of an application this way (a controller, a command, a job) makes PHPStan report every
error left unhandled. With nothing left, PHPStan prints the error type as `*NEVER*`, which is
accepted wherever `never` is required.

## Running it

`$pipeline($input)` runs it and gives the value it ends with, or the domain error.
`$pipeline->run($input, $observer)` does the same and tells an [observer](observing.md) about
every step. A pipeline is immutable: `pipe()` and the others give a new pipeline, so one can be
reused as a step of others.

## Glossary

| Word | Meaning |
| --- | --- |
| value track | the track carrying the value from step to step |
| error track | the track carrying domain errors past the steps, to a handler or out |
| step | a callable on the value track: value in, next value or domain error out |
| tee | a step whose value is ignored: the value it was given goes on |
| domain error | an object implementing `DomainError`, returned, not thrown |
| error handler | a callable on the error track, taking the errors its parameter names |
| `BrokenPipe` | the domain error an exception becomes |
| `#[NoThrow]` | marks code that does not throw; PHPStan checks it |
| construct | a pipeline made of pipelines: `choose`, `each`, `all`, `validateAll`, `validateEach` |
| `NotAccepted` | what a guard gives when the input is not for its pipeline (`choose`) |
| `NoneAccepted` | what `choose` gives when no pipeline accepted the input |
| `Invalid` | the one error holding every problem found by `validateAll` or `validateEach` |
| `never` | no error left: every one handled |
