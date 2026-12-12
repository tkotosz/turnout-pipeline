# Observing runs

`$pipeline->run($input, $observer)` runs a pipeline like `$pipeline($input)`, and tells an
`Observer` about every step, tee, construct and handler it goes through, nested ones too:

- `started(StepDescription $step, mixed $input)`: before it runs;
- `gave(StepDescription $step, mixed $output)`: it gave a value, or a domain error;
- `failed(StepDescription $step, Throwable $exception)`: it threw (the exception becomes a
  `BrokenPipe`, unless the code was marked `#[NoThrow]`).

An observer that also implements `ObservesEffects` is told `effect(StepDescription $step, Effect
$effect, mixed $answer)` for every effect a step marked `#[Effects]` yields, after it was answered
([Steps that yield effects](effects.md)).

Steps on the error track's way are not run, and not reported: only what ran is.

```php
<?php

declare(strict_types=1);

use RuntimeException;
use Throwable;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\StepDescription;
use Turnout\Pipeline\Observer;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Text
{
    public function __construct(public string $value)
    {
    }
}

final class Printed implements Observer
{
    public function started(StepDescription $step, mixed $input): void
    {
        echo "start $step->kind\n";
    }

    public function gave(StepDescription $step, mixed $output): void
    {
        echo "gave $step->kind: ", is_string($output) ? "'$output'" : get_debug_type($output), "\n";
    }

    public function failed(StepDescription $step, Throwable $exception): void
    {
        echo "failed $step->kind: {$exception->getMessage()}\n";
    }
}

$shout = Pipeline::for(Text::class)
    ->pipe(static fn (Text $t): string => strtoupper($t->value))
    ->pipe(static fn (string $s): string => $s === '' ? throw new RuntimeException('nothing to shout') : "$s!")
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');

$shout->run(new Text('hi'), new Printed());
$shout->run(new Text(''), new Printed());
```

```text
start step
gave step: 'HI'
start step
gave step: 'HI!'
start step
gave step: ''
start step
failed step: nothing to shout
start handler
gave handler: 'broken'
```

Observing never changes a run. When an observer throws, the run goes on as it would unobserved,
the observer is told nothing more of that run, and a warning (`E_USER_WARNING`) says which
observer threw what. An error handler that turns warnings into exceptions, as frameworks do,
does not change that either: the message goes to PHP's error log instead.

`Turnout\Pipeline\Trace\Recorder` is an observer recording a run for the viewer to replay: see
[Pipelines and runs as JSON](json.md). What the `StepDescription` an observer gets holds: see
[Describing pipelines](describing.md).
