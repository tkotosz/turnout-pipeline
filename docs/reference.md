# Reference

Every public class and method, in the `Turnout` namespace. Types are written as PHPStan reads
them.

## Pipeline

`Pipeline<TIn, TOut, TErr>`, immutable: every method that adds something gives a new pipeline.

| Method | What it does | Explained in |
| --- | --- | --- |
| `Pipeline::for(string\|Type $type, ?string $name = null)` | starts a pipeline taking a value of the class `$type`, or of the `Type` (`Type::string()`, `Type::listOf(User::class)`, `Type::anyOf(…)`); `$name` is what people read (the type with short class names by default). `Pipeline<A, A, never>` | [Getting started](getting-started.md), [any value](getting-started.md#a-pipeline-from-any-value) |
| `->pipe(callable $step, ?string $name = null)` | adds a step: a callable taking the value, or another pipeline; `$name` is what people read for it | [Concepts](concepts.md), [Constructs](constructs.md#a-pipeline-as-a-step) |
| `->tee(callable $action, ?string $name = null)` | adds an action whose result is ignored: the value goes on unchanged (a domain error it returns goes on the error track) | [Constructs](constructs.md#tee-a-side-effect) |
| `->pipeError(callable $handler, ?string $name = null)` | adds an error handler: it takes the errors its first parameter names; or a pipeline, taking the errors of the class it starts from | [Concepts](concepts.md#an-error-handler), [Constructs](constructs.md#a-pipeline-as-an-error-handler) |
| `->named(string $name)` | the same pipeline under another name | |
| `$pipeline($input)` | runs it: the value it ends with, or the domain error (`TOut\|TErr`) | [Concepts](concepts.md#running-it) |
| `->run(mixed $input, ?Observer $observer = null)` | runs it, telling the observer about every step | [Observing runs](observing.md) |
| `->describe()` | what it is: a `PipelineDescription` | [Describing pipelines](describing.md) |

## Type

`Turnout\Types\Type<T>`, from the `turnout/types` package: a type of value that PHPStan reads.

| Helper | The type |
| --- | --- |
| `Type::string()`, `Type::int()`, `Type::float()`, `Type::bool()`, `Type::null()`, `Type::mixed()` (or `Type::any()`) | `Type<string>`, … |
| `Type::value('active')` | `Type<'active'>` |
| `Type::of(User::class)` | `Type<User>` |
| `Type::listOf(User::class)`, `Type::nonEmptyListOf(User::class)` | `Type<list<User>>`, `Type<non-empty-list<User>>` |
| `Type::arrayOf(User::class, Type::string())` | `Type<array<string, User>>` |
| `Type::iterableOf(User::class)` | `Type<iterable<User>>` (an array's items checked by `matches()`, a `Traversable`'s trusted) |
| `Type::anyOf(Taken::class, Down::class)`, `Type::nullable(User::class)` | `Type<Taken\|Down>`, `Type<User\|null>` |
| `Type::allOf(Named::class, Dated::class)` | `Type<Named&Dated>` |

`->matches($value)` tells whether a value is of it (PHPStan narrows the value), `->toString()`
writes it as PHPDoc does. The package's README has the rest.

## Construct

| Method | What it gives | Explained in |
| --- | --- | --- |
| `Construct::choose(Pipeline ...$choices)` | the first pipeline that accepts the input (does not give `NotAccepted`); `NoneAccepted` when none does | [Constructs](constructs.md#choose-the-first-pipeline-that-accepts-the-input) |
| `Construct::each(Pipeline $each)` | the pipeline run for every item of an iterable, a list of their values out; the first error stops it | [Constructs](constructs.md#each-a-pipeline-for-every-item) |
| `Construct::all(array $parts)`, the parts by name | the parts run on one input, their values by name; the first error stops it | [Constructs](constructs.md#all-several-pipelines-on-one-input-their-values-by-name) |
| `Construct::validateAll(array $parts)`, the parts by name | every part runs; their values by name, or one `Invalid` with every error by the part's name | [Constructs](constructs.md#validateall-every-check-every-problem-at-once) |
| `Construct::validateEach(Pipeline $each)` | every item of an iterable runs; a list of their values, or one `Invalid` with every item's error by position | [Constructs](constructs.md#validateeach-every-item-every-problem-at-once) |

## Errors

| Class | What it is |
| --- | --- |
| `DomainError` | the interface every domain error implements: returned, never thrown |
| `BrokenPipe` | what an exception becomes: `$exception` (the `\Throwable`), `$step` (where it was thrown), `$name` (the step's name, if it was given one) |
| `NotAccepted` | what a guard returns when the input is not for its pipeline: `$reason` |
| `NoneAccepted` | what `choose` gives when no pipeline accepted the input |
| `Invalid<TErr>` | every problem found by `validateAll` or `validateEach`: `$errors`, by the part's name or the item's position |

## Attributes and interfaces

| Name | What it is |
| --- | --- |
| `#[NoThrow]` | marks a callable that does not throw; checked by PHPStan ([Exceptions](exceptions.md)) |
| `Observer` | `started()`, `gave()`, `failed()`: told about every step of a run ([Observing runs](observing.md)) |

## Descriptions

| Class | Fields |
| --- | --- |
| `Description\PipelineDescription` | `$name`, `$inputType`, `$steps` (a list of `StepDescription`) ([Describing pipelines](describing.md)) |
| `Description\StepDescription` | `$kind`, `$label`, `$inputType`, `$outputType`, `$holds` (the pipelines it holds), `$noThrow`, `$name` (the name given, or null) |

## Runs

| Name | What it is |
| --- | --- |
| `Trace\Traces($folder, Keep $keep = Keep::Failures, bool $values = false, int $most = 200)` | runs pipelines recording each run, keeps the traces as files ([Runs](runs.md)) |
| `->run(string $name, Pipeline $pipeline, mixed $input, ?string $label = null)` | runs it as `$pipeline($input)` does, and keeps the trace |
| `->runs(string $name)` | the runs kept of a pipeline, newest first |
| `->trace(string $name, string $id)` | one run kept, or null |
| `Trace\Keep::Every`, `Keep::Failures` | which runs are kept |
| `Trace\Recorder` | the observer recording one run: `events()` |

## Pictures

| Method | What it gives |
| --- | --- |
| `Picture\Export::of(PipelineDescription $pipeline)` | the pipeline as the viewer reads it (an array, for JSON) |
| `Picture\Mermaid::of(PipelineDescription $pipeline)` | the pipeline as a Mermaid flowchart |

## Command

| Command | What it does |
| --- | --- |
| `vendor/bin/turnout view [--pipelines pipelines.php] [--port 8070] [--traces var/traces]` | serves the viewer, and the runs kept to replay ([The viewer](viewer.md), [Runs](runs.md)) |
| `vendor/bin/turnout export [--pipelines pipelines.php]` | prints the pipelines as JSON |

## PHPStan

| Setting | Default | What it does |
| --- | --- | --- |
| `noThrow.attributes` | `[Turnout\NoThrow]` | the attributes that declare code throws nothing, beside `@throws void` |
| `noThrow.trustBuiltins` | `true` | code declaring it throws nothing may call PHP's built-in functions |

The rest is in [PHPStan](phpstan.md).
