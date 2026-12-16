# Reference

Every public class and method, in the `Turnout` namespace. Types are written as PHPStan reads
them.

## Pipeline

`Pipeline<TIn, TOut, TErr>`, immutable: every method that adds something gives a new pipeline.

| Method | What it does | Explained in |
| --- | --- | --- |
| `Pipeline::for(string\|Type $type, ?string $name = null)` | starts a pipeline taking a value of the class `$type`, or of the `Type` (`Type::string()`, `Type::listOf(User::class)`, `Type::anyOf(…)`); `$name` is what people read (the type with short class names by default). `Pipeline<A, A, never>` | [Getting started](getting-started.md), [any value](getting-started.md#a-pipeline-from-any-value) |
| `->pipe(callable\|string $step, ?string $name = null)` | adds a step: a callable taking the value, another pipeline, or a class named (a step, or one making a pipeline); `$name` is what people read for it | [Concepts](concepts.md), [Constructs](constructs.md#a-pipeline-as-a-step), [Steps named by class](by-class.md) |
| `->tee(callable\|string $action, ?string $name = null)` | adds an action whose result is ignored: the value goes on unchanged (a domain error it returns goes on the error track) | [Constructs](constructs.md#tee-a-side-effect) |
| `->pipeError(callable\|string $handler, ?string $name = null)` | adds an error handler: it takes the errors its first parameter names; or a pipeline, taking the errors of the class it starts from | [Concepts](concepts.md#an-error-handler), [Constructs](constructs.md#a-pipeline-as-an-error-handler) |
| `->named(string $name)` | the same pipeline under another name | |
| `$pipeline($input)` | runs it: the value it ends with, or the domain error (`TOut\|TErr`) | [Concepts](concepts.md#running-it) |
| `->run(mixed $input, ?Observer $observer = null, ?Answers $answers = null)` | runs it, telling the observer about every step, the answers answering the effects steps yield | [Observing runs](observing.md), [Steps that yield effects](effects.md) |
| `->describe()` | what it is: a `PipelineDescription` | [Describing pipelines](describing.md) |
| `->resolve(callable $resolver)` | the same pipeline with every class it names replaced by the object `$resolver` gives for it (and every class making a pipeline by that pipeline); itself when it names none. `Pipeline<TIn, TOut, TErr>` | [Steps named by class](by-class.md#resolving) |
| `->unresolved()` | the classes it names still to be resolved: `list<class-string>`; running a pipeline that has some is a `LogicException` | [Steps named by class](by-class.md#resolving) |

## Type

`Tkotosz\Types\Type<T>`, from the `tkotosz/types` package: a type of value that PHPStan reads.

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

## Constructs

| Method | What it gives | Explained in |
| --- | --- | --- |
| `Pipeline::choose(Pipeline ...$choices)`, or what makes each (a class named, too) | the first pipeline that accepts the input (does not give `NotAccepted`); `NoneAccepted` when none does | [Constructs](constructs.md#choose-the-first-pipeline-that-accepts-the-input) |
| `Pipeline::each(Pipeline $each)`, or what makes it | the pipeline run for every item of an iterable, a list of their values out; the first error stops it | [Constructs](constructs.md#each-a-pipeline-for-every-item) |
| `Pipeline::all(array $parts, ?string $into = null)`, the parts by name (pipelines, or classes making them) | the parts run on one input, their values by name (or, with `into`, an object of that class made of them by name); the first error stops it | [Constructs](constructs.md#all-several-pipelines-on-one-input-their-values-by-name) |
| `Pipeline::validateAll(array $parts, ?string $into = null)`, the parts by name (as for `all`) | every part runs; their values by name (or, with `into`, an object of that class), or one `Invalid` with every error by the part's name | [Constructs](constructs.md#validateall-every-check-every-problem-at-once) |
| `Pipeline::validateEach(Pipeline $each)`, or what makes it | every item of an iterable runs; a list of their values, or one `Invalid` with every item's error by position | [Constructs](constructs.md#validateeach-every-item-every-problem-at-once) |

## Errors

| Class | What it is |
| --- | --- |
| `DomainError` | the interface every domain error implements: returned, never thrown |
| `BrokenPipe` | what an exception becomes: `$exception` (the `Throwable`), `$step` (where it was thrown), `$name` (the step's name, if it was given one), `$hint` (what is likely missing, when the library can tell: a step yielding effects not marked) |
| `NotAccepted` | what a guard returns when the input is not for its pipeline: `$reason` (for people), and `$because` (an object saying why, for whoever answers `NoneAccepted`; the library gives it no meaning) |
| `NoneAccepted` | what `choose` gives when no pipeline accepted the input: `$declined`, each choice's `NotAccepted` in order |
| `Invalid<TErr>` | every problem found by `validateAll` or `validateEach`: `$errors`, by the part's name or the item's position |

## Attributes and interfaces

| Name | What it is |
| --- | --- |
| `#[NoThrow]` | marks a callable that does not throw; checked by PHPStan ([Exceptions](exceptions.md)) |
| `Observer` | `started()`, `gave()`, `failed()`: told about every step of a run ([Observing runs](observing.md)) |
| `ObservesEffects` | an `Observer` also told `effect()`: every effect a step yields, and its answer |
| `ObservesRuns` | an `Observer` also told `runStarted()` and `runEnded()` by whatever runs the pipeline, around a run as a whole; the library never calls them ([A run as a whole](observing.md#a-run-as-a-whole)) |
| `#[Effects]` | marks a step, tee or handler written as a generator yielding effects ([Steps that yield effects](effects.md)) |
| `Effect<TAnswer>` | what such a step yields: a question (`@implements Effect<bool>`) or a report |
| `Report` | an effect that only tells (`Effect<Stop>`): answered `null` to go on, `Stop` to end the step; not kept in a trace |
| `Answers` | `answer(Effect $effect)`: answers a run's effects, given to `run($input, $observer, $answers)`; `null` for not answered |

## Effects

| Name | What it is |
| --- | --- |
| `Ask::for(Effect $question)` | `yield from` it in a step: asks, and gives the answer typed by the question, or `null` |
| `Progress(int $done, ?int $total = null, ?string $label = null)` | a report of how far a step is; a trace keeps a step's last one |
| `Waiting()` | a report of nothing new yet, from a step waiting for input, so a `Stop` reaches it |
| `Stop()` | the answer to a report when the step is to end ([Stopping a step](effects.md#stopping-a-step)) |
| `Answer::to(string $effectClass, Closure $answer)` | how one kind of effect is answered; PHPStan checks the answer's type |
| `AnswersBy(Answer ...$answers)` | `Answers` from a list: the first for the effect's class answers; `asked()` lists the questions asked |

## Descriptions

| Class | Fields |
| --- | --- |
| `Description\PipelineDescription` | `$name`, `$inputType`, `$steps` (a list of `StepDescription`), `$madeBy`, `$file`, `$line` (the class that made it and where, or null) ([Describing pipelines](describing.md)) |
| `Description\StepDescription` | `$kind`, `$label`, `$inputType`, `$outputType`, `$holds` (the pipelines it holds), `$noThrow`, `$name` (the name given, or null), `$file` and `$line` (where it is written, or null), `$templates` (the template types its PHPDoc declares), `$effects` (marked `#[Effects]`: the effect classes it yields; its `$outputType` is then what its generator returns) |
| `Description\ComponentDescription` | a class on its own: `$class`, `$kind` (`component` or `pipeline`), `$inputType`, `$outputType`, `$noThrow`, `$file`, `$line`, `$templates`, `$effects`; `ComponentDescription::of(string $class)` describes one ([A class on its own](describing.md#a-class-on-its-own)) |
| `Description\TypedOutput` | an interface for a step that says what it gives (`outputType(): string`), where its `__invoke()` cannot: a generic class whose types only its object knows ([Describing pipelines](describing.md)) |

## As JSON

| Name | What it gives |
| --- | --- |
| `Export\PipelineExport::of(PipelineDescription $pipeline, ?string $root = null)` | the pipeline's document (`turnout.pipeline/1`): an array, for JSON; files relative to the root ([Pipelines and runs as JSON](json.md)) |
| `Export\ComponentExport::of(ComponentDescription $component, ?string $root = null)` | a class on its own as plain data, in the words of a document's stage (not a document) ([A class on its own](describing.md#a-class-on-its-own)) |
| `Trace\Recorder(Pipeline $pipeline, bool $values = false, array $describers = [], array $secrets = Recorder::SECRETS)` | the observer recording one run: give it to `run()`; values kept or not, the `Trace\Describer`s asked about objects, the words naming secrets |
| `->id()` | the run's id, made with the recorder: the one its document carries |
| `->trace(mixed $input, mixed $result, ?string $label = null)` | the run's document (`turnout.trace/1`), once it ended with a value or a domain error |
| `->thrown(mixed $input, Throwable $exception, ?string $label = null)` | the run's document, once an exception left it |

## PHPStan

| Setting | Default | What it does |
| --- | --- | --- |
| `noThrow.attributes` | `[]` | more attributes that declare code throws nothing, beside `@throws void` and `#[NoThrow]` |
| `noThrow.trustBuiltins` | `true` | code declaring it throws nothing may call PHP's built-in functions |

The rest is in [PHPStan](phpstan.md).
