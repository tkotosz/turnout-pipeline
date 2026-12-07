# Runs

The [viewer](viewer.md) shows what a pipeline is; recorded runs show what it did. An application
records its runs with `Turnout\Pipeline\Trace\Traces`, and the viewer replays them on the board: which
chips ran, what each gave, where an error started and where it went, what threw.

## Recording

`Traces` runs a pipeline as `$pipeline($input)` does, and keeps the run as a JSON file in a
folder, one folder per pipeline:

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\NoThrow;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Trace\Keep;
use Turnout\Pipeline\Trace\Traces;

require 'vendor/autoload.php';

final readonly class Text
{
    public function __construct(public string $value)
    {
    }
}

$shout = Pipeline::for(Text::class)
    ->pipe(static fn (Text $t): string => $t->value === '' ? throw new \RuntimeException('nothing to shout') : strtoupper($t->value))
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');

$folder = sys_get_temp_dir() . '/docs-traces-' . getmypid();
$traces = new Traces($folder, Keep::Failures);

echo $traces->run('Shout', $shout, new Text('hi'), 'hi'), ' ', $traces->run('Shout', $shout, new Text(''), 'empty'), "\n";

foreach ($traces->runs('Shout') as $run) {
    echo $run['label'], ': ', $run['failed'] ? 'failed' : 'fine', "\n";
}
array_map(unlink(...), glob("$folder/*/*.json") ?: []);
array_map(rmdir(...), [...glob("$folder/*") ?: [], $folder]);
```

```text
HI broken
empty: failed
```

- **What it keeps**: `Keep::Every` keeps every run; `Keep::Failures` (the default) keeps a run
  where something broke (a step threw) or that did not end with a value. A domain error handled
  on the way is the flow working (a route not taken, a 404 answered): not a failure.
- **How many**: at most `most:` files per pipeline (200 by default), the oldest removed first.
- **A label** (the fourth argument) tells runs apart in the viewer's list: `"GET /users/ada"`.
  The application chooses what it may show.
- **Values are left out** unless asked for (`values: true`): a trace keeps types (`Request`,
  `list(3)`), domain errors' and exceptions' classes, and times. Values may be personal data, and
  traces are files on disk. Kept, a value is short: a string quoted, a number, an object as its
  class and first fields (`Response(status: 409, body: "ada@example.com is taken")`), an
  exception as its message.
- An exception leaving the run (from code marked `#[NoThrow]` whose claim was wrong) is
  recorded, then thrown on.

`Turnout\Pipeline\Trace\Recorder` is the [observer](observing.md) underneath, for recording runs any
other way: `$pipeline->run($input, $recorder)`, then `$recorder->events()`.

## Replaying

Start the viewer with the folder of traces:

```sh
vendor/bin/turnout view --traces var/traces
```

- **The runs** of the pipeline on the board are listed in the panel, newest first: time, label,
  outcome, duration. Click one to replay it. Runs the application records while the viewer is
  open come in by themselves (the list is asked for every 2 seconds while the tab is shown).
- **The path** the run took is lit along the rails, the rest faded: read it left to right to see
  where it switched to the error rail and where a handler switched it back. Each lit segment
  carries what passed there (the value when it fits, its class otherwise; all of it on hover).
- **Each chip's header** says how it went: `✓`, an error `✖ UserAlreadyExists`, an exception
  `⚡ RuntimeException`, `×3` when it ran several times (the steps of an `each`), or `not run`.
- **Step inside** a construct or a nested pipeline: the run stays, its boards lit the same way.
- **Step by step**: ◀ and ▶ go through the run in order. The boards the step is on open by
  themselves, the path is lit only up to the step, the chip of the step is outlined (`running`
  while it runs, `not yet` for what is to come), and the bar says what happens: `step 12 of 24 ·
  SaveUser gives UserAlreadyExists(…)` (the breadcrumb above it says where). **Whole run** goes back.
- **Click a chip** to see what it took and gave in this run, in the panel; the Input and Output
  say what came in and what went out. A value kept opens to all of it: every field, nested ones
  indented (up to 4 levels, 50 items, 1000 characters a string).
- **Another run**: click it in the list; the replay goes on with it.
- **Stop replaying** with its button, or Esc on the top board: the board without a run again.
- **A run in a link** from someone else is replayed when it is kept here too; runs are files on
  each machine, so the viewer says when it is not.

Try it on the demo application (the `turnout/demo` repository): there, `php record.php` records a
few requests into `var/traces`, then `vendor/bin/turnout view --traces var/traces`. The demo's run
for a page that does not exist, replayed: `choose` gave `NoneAccepted`, its handler answered, the
last handler did not run.

![The demo application's run for GET /nowhere, replayed](images/example-run.png)
