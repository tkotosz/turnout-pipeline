# Observing runs

## Observer

`$pipeline->run($input, $observer)` runs a pipeline like `$pipeline($input)`, and tells an
`Observer` about every step, tee, construct and handler it goes through, nested ones too:

- `started(StepDescription $step, mixed $input)`: before it runs;
- `gave(StepDescription $step, mixed $output)`: it gave a value, or a domain error;
- `failed(StepDescription $step, \Throwable $exception)`: it threw (the exception becomes a
  `BrokenPipe`, unless the code was marked `#[NoThrow]`).

Steps on the error track's way are not run, and not reported: only what ran is.

```php
<?php

declare(strict_types=1);

use Pipeline\BrokenPipe;
use Pipeline\Description\StepDescription;
use Pipeline\NoThrow;
use Pipeline\Observer;
use Pipeline\Pipeline;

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

    public function failed(StepDescription $step, \Throwable $exception): void
    {
        echo "failed $step->kind: {$exception->getMessage()}\n";
    }
}

$shout = Pipeline::for(Text::class)
    ->pipe(static fn (Text $t): string => strtoupper($t->value))
    ->pipe(static fn (string $s): string => $s === '' ? throw new \RuntimeException('nothing to shout') : "$s!")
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

`Pipeline\Trace\Recorder` is an observer recording a run for the viewer to replay: see
[Runs](runs.md).

## describe()

`$pipeline->describe()` gives what a pipeline is, as plain objects: a `PipelineDescription` with
its `name`, `input` (a class) and `steps`, each a `StepDescription`:

- `kind`: `step`, `tee`, `handler`, `pipeline`, `choose`, `all`, `each`, `validateAll`,
  `validateEach`;
- `label`: its class, its function, or `closure at File.php:12`;
- `input` and `output`: its parameter and return types, as written (in PHPDoc when there, such
  as `list<User>`);
- `holds`: the pipelines it holds (a nested pipeline, the choices, the parts, the item pipeline);
- `noThrow`: whether it is marked `#[NoThrow]`;
- `name`: the name it was given (`pipe($fn, 'Price the order')`), or null.

The viewer's JSON (`Pipeline\Picture\Export::of($pipeline->describe())`) and the Mermaid picture
(`Pipeline\Picture\Mermaid::of(...)`) are made from it.
