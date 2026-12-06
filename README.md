# pipeline (working name)

Typed two-track pipelines for PHP. A flow is written by hand as a chain of small steps: values
travel on one track, domain errors on the other, and PHPStan knows, for every pipeline, what it
takes, the value it gives and every error it can end with.

```php
$createUser = Pipeline::for(Request::class, 'Create a user')
    ->pipe(new Route('POST', '/users'))      // Request → Request | NotAccepted
    ->pipe(new ParseUser())                  // Request → User | InvalidRequest
    ->pipe(new SaveUser($users))             // User → User | UserAlreadyExists
    ->pipe(new Created())                    // User → Response
    ->pipeError(static fn (UserAlreadyExists $e): Response => new Response(409, "$e->email is taken"))
    ->pipeError(static fn (InvalidRequest $e): Response => new Response(400, $e->why));

/** @return Pipeline<Request, Response, never> */      // every error handled: PHPStan checks it
function app(): Pipeline { … Construct::choose($createUser, $getUser) … }
```

- **Steps** are callables taking one value and returning the next value or a **domain error**
  (an object implementing `DomainError`, returned, never thrown). A step that throws gives a
  `BrokenPipe` error holding the exception, so no exception escapes a pipeline.
- **Error handlers** (`pipeError()`) take the errors their parameter names (a class or a
  union) and return a value (recovered) or another error. Other errors pass by. A handler that
  throws gives a `BrokenPipe` too, for the handlers after it. A handler can be a pipeline: it takes the errors of the class
  it starts from, which come in as its value (`Pipeline::for(UserAlreadyExists::class)->tee($log)->pipe($respond)`);
  exceptions in its steps become a `BrokenPipe`, as in any pipeline.
- **`tee()`** runs a dead-end action (send a mail, write a log) and passes the value on
  unchanged; a domain error it returns, or an exception, goes on the error track.
- **Constructs**, each a pipeline itself: `Construct::choose(...)` (the first pipeline whose
  guard does not give `NotAccepted`; `NoneAccepted` when none does), `Construct::each($p)`
  (over a list; the first item that fails gives its error),
  `Construct::all($a, $b)->into(fn (A $a, B $b) => …)` (several pipelines on one input, their
  values combined by a function you write, one parameter per part, in order).
- **Validation**: `Construct::validateAll($a, $b)->into(fn …)` and
  `Construct::validateEach($p)` run every part (every item) whatever fails, and give one
  `Invalid` error holding every problem by its position: a form shows all its errors at once.
  PHPStan knows what it holds (`Invalid<NameTooShort|EmailInvalid>`); a handler reading it says
  so in its PHPDoc (`@param Invalid<InvalidField> $invalid`, on a method or a function: PHPStan
  does not read it on an arrow function), since PHP's own type cannot. A
  `BrokenPipe` is never inside: something broken is not a validation problem.
- **`describe()`** gives a pipeline's structure (steps, handlers, constructs, their types), and
  `run($input, $observer)` tells an `Observer` about every step: the ground for showing flows
  and tracing runs.

The whole example is in `examples/Users`.

## Steps and handlers that do not throw

Every exception becomes a `BrokenPipe`, except in code marked `#[NoThrow]` (on a class, its
`__invoke`, a function or a closure), which says a step, tee, combining function or handler
throws nothing. The intended style: what can go wrong is returned as a domain error (a log that
cannot be written: `LogUnavailable`), and the callable is marked.

- a marked callable adds no `BrokenPipe` to the pipeline's errors; `never` at the edge needs the
  last BrokenPipe handler marked (an unmarked one could give a new BrokenPipe);
- PHPStan checks the claim (the library's rules): a marked body must not throw, nor call code
  that does not say it throws nothing (`#[NoThrow]` or `@throws void`); PHP's built-in
  functions are trusted, their stubs name what they really throw (`intdiv`, `json_decode`
  with the throw flag, division by what may be zero are reported). A marked arrow function may
  not call anything: PHPStan cannot check it call by call; use a closure. Nor may a marked body
  call a closure value: what it calls cannot be checked from there; use a method marked
  `#[NoThrow]`.
- At runtime, a marked callable that throws after all is not turned into a `BrokenPipe`: the run
  stops and the exception is thrown, so the types never say less than what happened. What no
  static check sees: a `TypeError` from untyped data, and fatal errors.

## Where it comes from

This is railway-oriented programming: two tracks, steps that can fail composed one after
another. The names its F# home uses, for the same things:

| Here | F# / functional programming |
| --- | --- |
| a step returning `Value\|SomeError` | a switch function returning `Result<'Value, 'Error>` (PHP's unions make the `Result` type unnecessary) |
| `pipe()` | `bind`, Kleisli composition `>=>`; and `map` for a step that cannot fail |
| `tee()` | `tee` |
| `pipeError()` | `mapError`, `orElse`, recover |
| `BrokenPipe` | `tryCatch`, here for every step |
| `Pipeline<Request, Response, never>` | an exhaustive match on the error type |
| `Construct::choose()` | `choose` in Suave and Giraffe (a handler giving `None` declines); `Alternative`, `<\|>` |
| `Construct::each()` | `traverse` (stopping at the first error) |
| `Construct::all()->into()` | applicative combination: `liftA2`, `<*>`, `mapN` |
| `Construct::validateAll()`, `validateEach()` | applicative validation: `Validation`, `Validated` |

## Pictures

`Mermaid::of($pipeline->describe())` draws a pipeline as a Mermaid flowchart: steps on the value
track (solid arrows), each domain error a step can give as a dashed arrow named after it, going
to the handler that takes it (or out of the pipeline when none does), constructs as boxes
holding their pipelines, and a route of a `choose` that does not take the input passing it on to
the next. It follows the types written on steps and handlers. `php examples/picture.php` writes
the example application's picture to `var/pictures/` (`users.html`: open it in a browser).

## The viewer

`vendor/bin/pipeline view` serves a read-only viewer on `http://127.0.0.1:8070`: the pipelines
an application lists in a `pipelines.php` (`return ['Users' => App::pipeline(...), …];`; another
file with `--pipelines`, another port with `--port`), each drawn as a board of chips and wires.
A step is a chip with a pin for its value and one for each domain error it can give; error wires
are dashed and end at the handler that takes them. A nested pipeline and every construct open on
a double click (Esc goes back). The viewer is built from its own repository and shipped here in
`dist/viewer`; applications need no Node.

`vendor/bin/pipeline export` prints the same descriptions as JSON (`Picture\Export`): each
stage's value types and domain errors listed apart, and where each error goes.

Try it on the example: `php bin/pipeline view --pipelines examples/pipelines.php`.

## PHPStan

`extension.neon` types what PHPDoc alone cannot: the errors an error handler removes, and
`Construct::all()->into()`, whose combining function is checked against the parts, in order. It
is picked up by `phpstan/extension-installer`, or included by hand.

## Developing it

```sh
composer install
vendor/bin/phpunit            # runtime, the example, and PHPStan run on tests/Fixtures
vendor/bin/phpstan analyse    # level max
```

`tests/Fixtures` holds files PHPStan analyses in the tests: `Types` asserts the types of
pipelines (`assertType()`), `Rules` and `Edge` hold the mistakes that must be reported.
