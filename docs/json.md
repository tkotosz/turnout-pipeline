# Pipelines and runs as JSON

The library gives a pipeline and a recorded run as plain data, ready for `json_encode()`: what a
viewer draws, or any other tool reads. Writing them to files (where, how many, which runs) is the
application's choice. Each document says what it is, so a reader needs no folder layout.

## A pipeline

`Turnout\Pipeline\Export\PipelineExport::of($pipeline->describe())` gives the pipeline with both
tracks worked out, so a reader needs no reasoning about types:

```php
<?php

declare(strict_types=1);

use RuntimeException;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Export\PipelineExport;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Text
{
    public function __construct(public string $value)
    {
    }
}

$shout = Pipeline::for(Text::class, 'Shout')
    ->pipe(static fn (Text $t): string => $t->value === '' ? throw new RuntimeException('nothing to shout') : strtoupper($t->value), 'Shout it')
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken', 'Answer broken');

$document = PipelineExport::of($shout->describe());

echo $document['format'], ' ', $document['name'], ', version of ', strlen($document['version']), " characters\n";
echo json_encode(array_map(static fn (array $stage): array => [$stage['id'], $stage['kind'], $stage['title']], $document['stages']), JSON_THROW_ON_ERROR), "\n";
```

```text
turnout.pipeline/1 Shout, version of 12 characters
[["0","step","Shout it"],["1","handler","Answer broken"]]
```

- **The document**: its `format` (`turnout.pipeline/1`), the pipeline's `name`, and its
  `version`: a hash of the rest, the same for the same pipeline and another when anything in it
  changes (a step added, a type changed). Where its stages are written is left out of it: moving
  code, or editing above it, makes no new version. Then what it takes (`inputType`), the `value` it gives,
  the `errors` that leave it, `throws` (the handler taking `BrokenPipe`, if any), `broken`
  (whether a `BrokenPipe` can leave it), and its `stages`.
- **Every stage**: an `id`, its `kind`, a `title` people read (the name it was given, the name
  an object gives itself with `__toString()`, its class, or a closure's types), a `detail` (its class by its full name, its function
  or method, or a closure with its file's name and line), where it is written when known (`file`
  and `line`: below), its
  `inputType`, its `value` (the types it gives on the value track), its `errors` (the domain
  errors it gives), `routes` (each error → the id of the handler after it that takes it, or
  `out`), and `breaks` (whether an exception in it becomes a `BrokenPipe`). A handler also lists
  the errors it `takes`. A generic step's types have its template types bound by what the stage
  before gives: a step with `@param T $in` and `@return Negotiated<T>`, after one giving
  `Matched<array{}>`, takes `Matched<array{}>` and gives `Negotiated<Matched<array{}>>`. A
  template type nothing binds stays as written.
- **A pipeline a class made** (a class named, or an object, whose `__invoke()` returns it: a
  route's pipeline chosen by `choose`): that class (`madeBy`, its full name), and `file` and
  `line` of its `__invoke()`, as a stage's. The document itself, and every pipeline in it, may
  have them.
- **What a step yields**: a step, tee or handler marked `#[Effects]` lists its `effects` (the
  effects its declared yield type names: `["ConfirmDeletion", "Progress"]`), and its `value` and
  `errors` are what its generator returns.
- **What a stage holds**: a nested pipeline, a handler or a tee given a pipeline, and an `each`
  hold it as `pipeline`; a `choose` its `choices`; an `all` its `parts`, each with its `name`.
- **Where a stage is written**: `file` and `line` of its `__invoke()`, method, function or
  closure; for a pipeline a class makes, that class's `__invoke()`; for a construct, the call that
  made it (`Pipeline::choose(` in the code). The file is relative to the root given
  (`PipelineExport::of($description, $projectRoot)`: `src/Users/GetUser.php`). A file of a
  package installed through a symlink (a Composer path repository) is given where the project's
  `vendor/` has it (`vendor/acme/lib/src/Step.php`). With no root, its name only; outside the root
  and its packages, none: never a name a link would not find. A document never holds a path from
  a machine's root, so it can be shared; a viewer that knows the root turns it into a link. A
  pipeline given as an object has none.
- **A construct's title** is its name: `choose`, `validate all`, `each Item`, or the name given to
  it (`->pipe(Pipeline::choose(…), 'Choose the endpoint')`, or
  `Pipeline::choose(…)->named('Choose the endpoint')`).
- **What the type names stand for** (`types`, on the document): every class a stage takes or
  gives (values, domain errors, a generic's arguments) and the library's own errors, by the short
  name the document writes, with its full `name`, its `kind` (class, interface, enum), `file` and
  `line` (as a stage's), its doc comment's first sentence (`summary`), and a class's public
  `fields` with their types (the doc comment's when it says more) or an enum's `cases`. A short
  name two classes share is left out: the document's names cannot tell them apart. Like where
  stages are written, it is not part of the `version`.
- **A stage's id is its position**: `3` is the pipeline's fourth stage; inside what a stage
  holds, the holder's id, the pipeline's key there (`0` for its one pipeline, a choice's index, a
  part's name, URL-encoded, its dots too: `a%2Eb`) and the index: `2.1.0`, `4.user.1`. A construct used as a step (`->pipe(Pipeline::choose(…))`)
  is the construct itself, under the step's id.

## A run

`Turnout\Pipeline\Trace\Recorder` is an [observer](observing.md): give it to `run()`, then ask
it for the run, once it has ended:

```php
<?php

declare(strict_types=1);

use RuntimeException;
use Throwable;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Trace\Recorder;

require 'vendor/autoload.php';

final readonly class Text
{
    public function __construct(public string $value)
    {
    }
}

$shout = Pipeline::for(Text::class, 'Shout')
    ->pipe(static fn (Text $t): string => $t->value === '' ? throw new RuntimeException('nothing to shout') : strtoupper($t->value), 'Shout it')
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken', 'Answer broken');

foreach (['hi', ''] as $value) {
    $input = new Text($value);
    $recorder = new Recorder($shout);
    try {
        $result = $shout->run($input, $recorder);
        $trace = $recorder->trace($input, $result, label: "shout '$value'");
    } catch (Throwable $exception) {
        // code that declared it throws nothing, and threw: the run is kept, the exception goes on
        $trace = $recorder->thrown($input, $exception, label: "shout '$value'");
        throw $exception;
    }
    $events = array_map(static fn (array $e): string => "{$e['stage']} {$e['event']}", $trace['events']);
    echo $trace['format'], ' ', $trace['label'], ': ', $trace['outcome'], $trace['failed'] ? ', failed' : '', ' (', implode(', ', $events), ")\n";
}
```

```text
turnout.trace/1 shout 'hi': value (0 in, 0 out)
turnout.trace/1 shout '': value, failed (0 in, 0 failed, 1 in, 1 out)
```

- **The document**: its `format` (`turnout.trace/1`), an `id` (the time the recorder was made,
  and a few random characters: `20261215-093000-123456-a1b2`), the `pipeline` it ran and the `version` it ran on (the export's), the
  `label` the application gave it (`"GET /users/ada"`: the application chooses what it may show),
  when (`at`) and how long (`ms`), the `outcome` (`value`, `error`, or `thrown`), whether it
  `failed`, the `input` and the `result`, and its `events`.
- **The id is known before the run ends**: `$recorder->id()` gives it from the moment the recorder
  is made, the one its document carries, so a log line or a span written while the run goes can
  name the run.
- **Every event**: the `stage` (its id in the pipeline's document), the `event` (`in`, `out`, or
  `failed` when it threw), the `value` it took or gave, and the time since the run started (`ms`).
  A step that yields effects ([Steps that yield effects](effects.md)) adds `asked` for each
  question, with its `answer`, and `progress` for its last `Progress`, written when it ends, with
  `progress` (`done`, `total`, `label`) kept whether values are kept or not.
- **Where it threw**: an exception (what a step threw, a `BrokenPipe`, an exception that left the
  run) is kept with `at`, the `file` and `line` it was thrown at, whether values are kept or not
  (a place in the code is not personal data; its message is a value). Thrown in an installed
  package (under `vendor/`), `at` also gives `from`: the nearest place of the stack trace outside
  `vendor/`, where the project's own code called into the package. Given the project's folder
  (`new Recorder($pipeline, root: $projectRoot)`), the files are relative to it
  (`src/Infrastructure/Users.php`), and a place outside it is left out, as an export gives its
  steps' files; without it, they are as PHP gave them.
- **Failed** means something broke (a step threw) or the run did not end with a value. A domain
  error handled on the way is the flow working (a route not taken, a 404 answered): not a failure.
- **Values are left out** unless asked for (`new Recorder($pipeline, values: true)`): a trace
  keeps types (`Request`, `list(3)`), domain errors' and exceptions' classes, and times. Values
  may be personal data. Kept, a value is short: a string quoted, a number, an object as its class
  and first fields (`Response(status: 409, body: "ada@example.com is taken")`), an exception as
  its message; and in full, up to 5 levels, 50 items and 1000 characters a string.
- **An object is read from its public fields**, or from what a describer makes of it: an object
  keeping its data private (an HTTP request) is otherwise only its class. A describer implements
  `Trace\Describer` (`describe(object $value): ?array`: its fields, or null for an object it does
  not know); the recorder takes a list of them (`new Recorder($pipeline, values: true,
  describers: [new HttpMessages()])`) and asks each in turn.
- **Secrets are kept as `***`**: a field, an array key or a header whose name holds one of the
  words of `Recorder::SECRETS` (`password`, `passwd`, `secret`, `token`, `authorization`,
  `cookie`, `apikey`, `session`, `credential`; any case, `-` and `_` ignored: `X-Api-Key`,
  `csrf_token`), or of the words given instead (`secrets: [...]`). What a step takes and gives
  is masked as a whole when the step is named so (its class `HashPassword`, its name `Check the
  password`) or sits in a part of `all` named so (`'password' => …`): its type stays.

## Their schemas

Both formats have a JSON Schema (draft 2020-12), in the `tkotosz/turnout-schemas` package (Composer) and
`@turnout/schemas` (npm, with TypeScript types): `pipeline.schema.json` and `trace.schema.json`.
They are strict: a field the format does not describe is an error, so a new field comes with a new
format version. The library's tests check every document they make against them.

## Keeping them

What to keep is the application's: a pipeline's document once per version, every run in
development and only the failed ones in production, as files in a folder, in a database, or sent
elsewhere. The documents name their format, pipeline and version, so a reader pairs a run with
the version of the pipeline it ran on, wherever the files are.

## Viewing them

The Turnout viewer (to be released, a repository of its own) is started on the folders holding the
documents, draws every pipeline as a railway, replays the runs on them, and shows new files as they
come in. The Turnout demo application (to be published) writes its documents to look at:

![The demo application's Sign up use case, in the viewer](images/example-create-user.png)
