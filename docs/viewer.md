# The viewer

A read-only viewer draws an application's pipelines as railways: for learning how a flow goes,
and for finding where an error ends up. Nothing in it can be edited; the code is the source.

## Running it

List the pipelines to show in a PHP file returning them by name (by default `pipelines.php` in
the current folder):

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\Pipeline;
use Turnout\Types\Type;

require 'vendor/autoload.php';

// your application's pipelines, by the name the viewer lists them under
$greet = Pipeline::for(Type::string(), 'Greet')->pipe(static fn (string $name): string => "Hello, $name!");

return ['Greet' => $greet];
```

Then serve it, and open `http://127.0.0.1:8070`:

```sh
vendor/bin/turnout view                                   # pipelines.php, port 8070
vendor/bin/turnout view --pipelines app/pipelines.php --port 8071
```

The viewer is shipped built in the package (`dist/viewer`): an application needs no Node. Stop it
with Ctrl+C.

`vendor/bin/turnout export` prints the same pipelines as JSON (each stage's value types and
domain errors listed apart, where each error goes, whether an exception can come out of it): the
format the viewer reads, for other tools.

## Reading a board

The pictures on this page are of the demo application (the `turnout/demo` repository, served there
with `vendor/bin/turnout view`): its Create a user route.

![The demo application's Create a user](images/example-create-user.png)

- **Two rails** run through every chip: the **value rail** on top (solid, colored by type) and
  the **error rail** below (dashed, red).
- **Labels on the rails** between two chips say what they carry there: the value's type above
  the value rail, the errors so far below the error rail. Read along the error rail to see the
  union grow at each step and shrink at each handler.
- **A chip** is a step (blue), an error handler (red), a tee (teal), or something that opens
  (purple: a nested pipeline, a construct). Its title is the name it was given
  (`pipe($fn, 'Price the order')`), its class, or a closure's types.
- **The hub** (the white dot) is where a chip switches rails: a step's domain errors curve down
  to the error rail (`+ UserAlreadyExists`), a handler's recovered value curves up (`takes …`).
- **`⚡ BrokenPipe`** on the error rail is what an exception becomes: it appears after every chip
  not marked `#[NoThrow]`, and disappears at the handler that takes it. The **⚡ BrokenPipe**
  switch at the top right hides it, and the handlers taking it alone, to read the domain flow by
  itself; the board is laid out again without them. (Replaying a run where something broke draws
  it anyway: the run's path goes along it.)
- **Input and Output** chips are the board's ends. The Output says `never ✓` when no error is
  left.

## Stepping inside

Double-click a chip marked **⤵ opens**: a nested pipeline, a handler that is a pipeline, or a
construct. The breadcrumb at the top leads back; Esc goes back one level, and so does the
browser's back button. The address says where you are (the boards opened, by their titles as
slugs, the chip picked, the run replayed and its step), so a reload lands in the same place and a
link to it can be shared: `http://127.0.0.1:8070/Users/choose/create-a-user?chip=saveuser`.
Inside:

- **choose**: the choices in turn. The input comes on the value rail into the first choice;
  what a choice does not accept goes on a middle rail to the next; the last one not accepting it
  gives `NoneAccepted`.

  ![Inside the demo's choose: its five routes](images/example-choose.png)

- **all, validateAll**: the parts in a column, each by its name, the input split to each, every
  part's two rails going straight into the chip gathering their values by name. The errors leave
  together: "the first error" (all) or "collected → Invalid" (validateAll).

  ![Inside the demo's sign-up validation: five checks](images/example-validate-all.png)

- **each, validateEach**: the pipeline run for every item.
- **A handler that is a pipeline**: the error it takes comes in as its value.

## The panel

Click a chip to see what it is in the panel on the right: its class (or closure, with its file and
line), what it takes and gives, each error it can give and where that error goes, and what an
exception in it becomes.

## Runs

Started with `--traces <folder>`, the viewer lists the runs an application recorded, and replays
one on the board: see [Runs](runs.md).

## The board moves

Drag the board to move it, and use the mouse wheel to zoom.
