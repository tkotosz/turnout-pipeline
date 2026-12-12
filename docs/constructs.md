# Constructs

Beyond a straight line of steps, a few constructs cover the shapes flows take: a side effect, a
reused piece, a handler with steps of its own, a choice between routes, many items, several pieces
of work on one input, validation that reports every problem at once. Each is a pipeline itself,
so they nest. Each picture is the viewer's board of the example above it, drawn from its [JSON](json.md).

Each example ends with a handler taking `BrokenPipe` (what an exception becomes), marked
`#[NoThrow]`: the result is then never an error, and PHPStan knows it is a value. See
[Exceptions](exceptions.md).

## tee: a side effect

`tee($action)` runs an action and lets the value it was given go on, unchanged: sending a mail,
writing a log, counting. A domain error the action returns goes on the error track (a log that
could not be written); an exception becomes a `BrokenPipe`.

<!-- Viewer: constructs-tee $place -->
```php
<?php

declare(strict_types=1);

use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Order
{
    public function __construct(public int $id)
    {
    }
}

$sent = [];
$place = Pipeline::for(Order::class)
    ->tee(static function (Order $order) use (&$sent): void {
        $sent[] = "confirmation for order $order->id";
    })
    ->pipe(static fn (Order $order): string => "order $order->id placed")
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'Something broke.');

echo $place(new Order(7)), "\n", implode("\n", $sent), "\n";
```

```text
order 7 placed
confirmation for order 7
```

On a board a tee is a chip on the value track whose value is the one it was given:

![The pipeline above: a tee, then a step](images/constructs-tee.png)

## A pipeline as a step

A pipeline is a callable: `pipe()` takes another pipeline as a step. What it ends with is sorted
by type, as a step's result is: its value goes on, and the errors it can end with join the outer
pipeline's. Use it to name and reuse a piece of a flow.

<!-- Viewer: constructs-nesting $shout -->
```php
<?php

declare(strict_types=1);

use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Text
{
    public function __construct(public string $value)
    {
    }
}

final readonly class Blank implements DomainError
{
}

$clean = Pipeline::for(Text::class, 'Clean the text')
    ->pipe(static fn (Text $t): Text|Blank => trim($t->value) === '' ? new Blank() : new Text(trim($t->value)));

$shout = Pipeline::for(Text::class, 'Shout')
    ->pipe($clean)
    ->pipe(static fn (Text $t): string => strtoupper($t->value) . '!')
    ->pipeError(static fn (Blank $e): string => '(nothing to say)')
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'Something broke.');

echo $shout(new Text('  hello ')), "\n", $shout(new Text('   ')), "\n";
```

```text
HELLO!
(nothing to say)
```

![The pipeline above: a nested pipeline (it opens)](images/constructs-nesting.png)

## A pipeline as an error handler

`pipeError()` takes a pipeline too: it handles the errors it takes (the class given to
`Pipeline::for()`, or several with `Type::anyOf(Taken::class, Down::class)`), which come in as its
**value**. Use it when handling an error takes steps of its own: log, then answer.
What it ends with is sorted by type, as a handler's result is: a value goes back on the outer
value track, a domain error on the outer error track. A pipeline that ends with the error it took
(after logging it, say) keeps it an error.

<!-- Viewer: constructs-handler-pipeline $pay -->
```php
<?php

declare(strict_types=1);

use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Payment
{
    public function __construct(public int $cents)
    {
    }
}

final readonly class Declined implements DomainError
{
    public function __construct(public string $why)
    {
    }
}

$log = [];
$answerDeclined = Pipeline::for(Declined::class, 'Answer a decline')
    ->tee(static function (Declined $d) use (&$log): void {
        $log[] = "declined: $d->why";
    })
    ->pipe(static fn (Declined $d): string => 'Your card was declined.');

$pay = Pipeline::for(Payment::class)
    ->pipe(static fn (Payment $p): string|Declined => $p->cents > 10000 ? new Declined('over the limit') : 'Paid.')
    ->pipeError($answerDeclined)
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'Something broke.');

echo $pay(new Payment(500)), "\n", $pay(new Payment(50000)), "\n", implode("\n", $log), "\n";
```

```text
Paid.
Your card was declined.
declined: over the limit
```

![The pipeline above: a handler that is a pipeline (it opens)](images/constructs-handler-pipeline.png)

## choose: the first pipeline that accepts the input

`Pipeline::choose($a, $b, …)` tries its pipelines in order, and the first that **accepts** the
input gives the result. A pipeline declines by returning `NotAccepted` from a guard step (a
route that does not match); the input then goes on to the next. When none accepts it, `choose`
gives `NoneAccepted`. Errors other than `NotAccepted` are the choice's own: they leave `choose`. `NoneAccepted` keeps
what each choice gave (`$declined`), and a guard that knows why it declined says so in
`NotAccepted`'s `$because`, an object of its own: the framework's routes say a path matched with
another method, and the application answers 405.

<!-- Viewer: constructs-choose $cli › choose -->
```php
<?php

declare(strict_types=1);

use Closure;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Command
{
    public function __construct(public string $name)
    {
    }
}

$only = static fn (string $name): Closure => static fn (Command $c): Command|NotAccepted => $c->name === $name ? $c : new NotAccepted("not $name");

$cli = Pipeline::for(Command::class)
    ->pipe(Pipeline::choose(
        Pipeline::for(Command::class, 'Greet')->pipe($only('greet'))->pipe(static fn (Command $c): string => 'Hello!'),
        Pipeline::for(Command::class, 'Leave')->pipe($only('leave'))->pipe(static fn (Command $c): string => 'Bye!'),
    ))
    ->pipeError(static fn (NoneAccepted $e): string => 'Unknown command.')
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'Something broke.');

echo $cli(new Command('greet')), ' ', $cli(new Command('leave')), ' ', $cli(new Command('dance')), "\n";
```

```text
Hello! Bye! Unknown command.
```

PHPStan types `choose` with the errors of its pipelines, `NotAccepted` replaced by
`NoneAccepted`. On a board (inside the `choose` above) the input comes on the value track into the first
choice; what a choice does not accept goes on a middle track to the next:

![Inside the choose above](images/constructs-choose.png)

### What makes a pipeline

A choice may also be what **makes** a pipeline: a callable taking nothing and returning it,
typically a class whose constructor takes what the pipeline needs and whose `__invoke()` returns
the pipeline. `choose` calls it once, when it is built, and PHPStan types it as the pipeline it
makes. `each` and `validateEach` take one the same way.

```php
<?php

declare(strict_types=1);

use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NoneAccepted;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Command
{
    public function __construct(public string $name)
    {
    }
}

/** The greet command: what it needs in its constructor, its pipeline made by __invoke(). */
final readonly class Greet
{
    public function __construct(private string $greeting)
    {
    }

    /** @return Pipeline<Command, string, NotAccepted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Command::class, 'Greet')
            ->pipe(static fn (Command $c): Command|NotAccepted => $c->name === 'greet' ? $c : new NotAccepted('not greet'))
            ->pipe(fn (Command $c): string => $this->greeting);
    }
}

$leave = Pipeline::for(Command::class, 'Leave')
    ->pipe(static fn (Command $c): Command|NotAccepted => $c->name === 'leave' ? $c : new NotAccepted('not leave'))
    ->pipe(static fn (Command $c): string => 'Bye!');

$cli = Pipeline::for(Command::class)
    ->pipe(Pipeline::choose(new Greet('Hello!'), $leave))
    ->pipeError(static fn (NoneAccepted $e): string => 'Unknown command.')
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'Something broke.');

echo $cli(new Command('greet')), ' ', $cli(new Command('leave')), ' ', $cli(new Command('dance')), "\n";
```

```text
Hello! Bye! Unknown command.
```

A maker goes only where a pipeline goes. Where a step goes (`pipe`, `tee`, `pipeError`), any
callable is a step, one taking nothing included, so a maker there is called:
`->pipeError(($answerConflict)())`. The parts of `all` and `validateAll` are pipelines too: their
types are read from each part's own type. Named by its class instead (`AnswerConflict::class`), a
maker goes anywhere, those included: see [Steps named by class](by-class.md).

## each: a pipeline for every item

`Pipeline::each($pipeline)` runs a pipeline for every item of an iterable (an array, a collection
object, a generator) and gives the list of their values, in the order the items came. The first
item that ends with an error stops it, and that error is the result. Keys are not kept: what comes
out is always a list.

<!-- Viewer: constructs-each $formatAll -->
```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Price
{
    public function __construct(public int $cents)
    {
    }
}

final readonly class Negative implements DomainError
{
    public function __construct(public int $cents)
    {
    }
}

$format = Pipeline::for(Price::class, 'Format a price')
    ->pipe(static fn (Price $p): string|Negative => $p->cents < 0 ? new Negative($p->cents) : sprintf('%.2f', $p->cents / 100));

$formatAll = Pipeline::each($format);

$all = $formatAll([new Price(250), new Price(1999)]);
$stopped = $formatAll([new Price(250), new Price(-5), new Price(-7)]);
echo is_array($all) ? implode(', ', $all) : 'an error', "\n";
echo $stopped instanceof Negative ? "stopped at $stopped->cents" : 'no error', "\n";
```

```text
2.50, 19.99
stopped at -5
```

Its type: `Pipeline<iterable<Price>, list<string>, Negative|BrokenPipe>`: a typed collection
(`Prices implements IteratorAggregate<int, Price>`) goes in as it is, and so does a generator.

Items need not be objects: an item pipeline taking a
[`Type`](getting-started.md#a-pipeline-from-any-value) runs over items of that type, so
`Pipeline::each(Pipeline::for(Type::string())->pipe($checkEmail))` runs over an
`iterable<string>`.

![The each above](images/constructs-each.png)

## all: several pipelines on one input, their values by name

`Pipeline::all(['first' => $a, 'second' => $b, …])` runs several pipelines on the same input, in
order, each under a name, and gives their values by name: `array{first: int, second: int}`. The
first part that ends with an error stops it. The step after it does what it likes with the values,
like any step: you see it on the board, with its own errors. Use it for independent pieces of work
on one request: two lookups, a user and their settings.

<!-- Viewer: constructs-all $compare › all -->
```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Request
{
    public function __construct(public string $first, public string $second)
    {
    }
}

final readonly class Unknown implements DomainError
{
    public function __construct(public string $name)
    {
    }
}

$ages = ['ada' => 36, 'alan' => 41];
$find = static fn (string $name): int|Unknown => $ages[$name] ?? new Unknown($name);

$compare = Pipeline::for(Request::class)
    ->pipe(Pipeline::all([
        'first' => Pipeline::for(Request::class)->pipe(static fn (Request $r): int|Unknown => $find($r->first)),
        'second' => Pipeline::for(Request::class)->pipe(static fn (Request $r): int|Unknown => $find($r->second)),
    ]))
    ->pipe(static fn (array $ages): string => $ages['first'] > $ages['second'] ? 'older' : 'not older', 'Compare');

$result = $compare(new Request('alan', 'ada'));
$missing = $compare(new Request('bob', 'carl'));
echo is_string($result) ? $result : 'an error', "\n";
echo $missing instanceof Unknown ? "no one called $missing->name" : 'found', "\n";
```

```text
older
no one called bob
```

Every part is named: a part given by position is refused (by PHPStan, and at runtime). PHPStan
knows the values' shape, so the step after `all` is checked like any step: `$ages['third']` is
reported, and so is a value of the wrong type.

![Inside the all above](images/constructs-all.png)

To make an object of the values, name its class: `into: Profile::class` gives each value to the
constructor's parameter of its name. PHPStan types the result as the class. An exception from the
constructor is a `BrokenPipe`, as a step's is; a class that does not exist is refused when the
pipeline is built. Without `into`, the values by name, as above.

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Request
{
    public function __construct(public string $id)
    {
    }
}

final readonly class Profile
{
    public function __construct(public string $user, public int $orders)
    {
    }
}

$profile = Pipeline::for(Request::class)
    ->pipe(Pipeline::all([
        'user' => Pipeline::for(Request::class)->pipe(static fn (Request $r): string => "user $r->id"),
        'orders' => Pipeline::for(Request::class)->pipe(static fn (Request $r): int => 3),
    ], into: Profile::class));

$made = $profile(new Request('7'));
echo $made instanceof Profile ? "$made->user, $made->orders orders" : 'an error', "\n";
```

```text
user 7, 3 orders
```

## validateAll: every check, every problem at once

`Pipeline::validateAll(['name' => $a, 'email' => $b, …])` is `all` for validation: **every** part
runs, whatever fails. When all succeed, it gives their values by name, or, with `into`, an object
of that class made of them (`into: ValidSignUp::class`: what the checks gave, typed, not the raw
input again). Otherwise the result is one
`Invalid` error holding every failing part's error, by the part's name: a form shows all its
problems at once, each by its field. PHPStan knows what an `Invalid` holds (`Invalid<Problem>`); a
handler reading it says so in its PHPDoc, on a function or a method (PHPStan does not read PHPDoc
on an arrow function).

<!-- Viewer: constructs-validate-all $signUp › validate all -->
```php
<?php

declare(strict_types=1);

use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Form
{
    public function __construct(public string $name, public string $email)
    {
    }
}

final readonly class Account
{
    public function __construct(public string $name, public string $email)
    {
    }
}

final readonly class Problem implements DomainError
{
    public function __construct(public string $what)
    {
    }
}

/** @param Invalid<Problem> $invalid */
function report(Invalid $invalid): string
{
    return implode('; ', array_map(static fn (string $field, Problem $p): string => "$field: $p->what", array_keys($invalid->errors), $invalid->errors));
}

$signUp = Pipeline::for(Form::class)
    ->pipe(Pipeline::validateAll([
        'name' => Pipeline::for(Form::class)->pipe(static fn (Form $f): string|Problem => strlen($f->name) >= 2 ? $f->name : new Problem('too short')),
        'email' => Pipeline::for(Form::class)->pipe(static fn (Form $f): string|Problem => str_contains($f->email, '@') ? $f->email : new Problem('no @')),
    ]))
    ->pipe(static fn (array $fields): Account => new Account(...$fields), 'Make the account')
    ->pipe(static fn (Account $a): string => "Welcome, $a->name")
    ->pipeError(report(...))
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'Something broke.');

echo $signUp(new Form('ada', 'ada@example.com')), "\n";
echo $signUp(new Form('x', 'nope')), "\n";
```

```text
Welcome, ada
name: too short; email: no @
```

A `BrokenPipe` is never inside an `Invalid`: something broken is not a validation problem, and
is given as it is. On a board the parts stand in a column, each named, going straight into the
chip gathering their values by name; their errors are collected into one:

![Inside the validateAll above](images/constructs-validate-all.png)

## validateEach: every item, every problem at once

`Pipeline::validateEach($pipeline)` is `each` for validation: **every** item runs, and the
result is the list of their values, or one `Invalid` holding every failing item's error by the
item's position: 0, 1, 2, … in the order the items came, whatever the input's keys (an import
that reports every bad row).

<!-- Viewer: constructs-validate-each $importAll -->
```php
<?php

declare(strict_types=1);

use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Row
{
    public function __construct(public string $email)
    {
    }
}

final readonly class BadEmail implements DomainError
{
}

/** @param Invalid<BadEmail> $invalid */
function rows(Invalid $invalid): string
{
    return 'bad rows: ' . implode(', ', array_map(static fn (int $row): int => $row + 1, array_keys($invalid->errors)));
}

$import = Pipeline::for(Row::class, 'Check a row')
    ->pipe(static fn (Row $r): string|BadEmail => str_contains($r->email, '@') ? $r->email : new BadEmail());

$importAll = Pipeline::for(Row::class)
    ->pipe(static fn (Row $first): array => [$first, new Row('nope'), new Row('alan@example.com'), new Row('x')])
    ->pipe(Pipeline::validateEach($import))
    ->pipe(static fn (array $emails): string => count($emails) . ' imported')
    ->pipeError(rows(...))
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'Something broke.');

echo $importAll(new Row('ada@example.com')), "\n";
```

```text
bad rows: 2, 4
```

![The pipeline above: a validate each, then the count](images/constructs-validate-each.png)

## Which one

| You have | Use |
| --- | --- |
| a side effect that must not change the value | `tee()` |
| a piece of a flow to name or reuse | a pipeline as a step |
| handling an error that takes steps (log, then answer) | a pipeline as an error handler |
| several routes, the first that fits | `Pipeline::choose()` with `NotAccepted` guards |
| many items, stop at the first that fails | `Pipeline::each()` |
| many items, report every one that fails | `Pipeline::validateEach()` |
| independent work on one input, the values by name | `Pipeline::all()` |
| checks on one input, report every problem | `Pipeline::validateAll()` |
| questions answered from a part's own input (a request) | `Pipeline::answering()` ([Steps that yield effects](effects.md)) |
