# PHPStan

The library is typed with PHPDoc generics, written with two general PHPStan extensions, neither
knowing anything of pipelines:

- **`tkotosz/phpstan-utility-types`**: types computed from other types, as TypeScript has them:
  `Exclude<T, U>` and `Extract<T, U>` (what a step gives split into values and domain errors; what
  a handler leaves of the errors), `TemplateTypes<T, Class, 'Name'>` and `IntersectionOf<T>` (the
  values and the input of `all()`).
- **`tkotosz/phpstan-no-throw`**: code declaring it throws nothing (`@throws void`, `#[NoThrow]`
  from `tkotosz/no-throw`, or another attribute listed), checked call by call; `DeclaredThrows<'param', T>`, which `pipe()` uses to add a
  `BrokenPipe` unless the step declares it throws nothing.

The library's own extension, `turnout/phpstan-extension`, brings both and reads a class named
for a step as its object. Install it for development, as PHPStan is
(`composer require --dev turnout/phpstan-extension`); the library itself needs none of them to
run. With `phpstan/extension-installer` all three are picked up by themselves; otherwise include
them:

```yaml
includes:
    - vendor/tkotosz/phpstan-utility-types/extension.neon
    - vendor/tkotosz/phpstan-no-throw/extension.neon
    - vendor/turnout/phpstan-extension/extension.neon
```

## What it types

| Call | Type it gives |
| --- | --- |
| `Pipeline::for(A::class)` | `Pipeline<A, A, never>` |
| `Pipeline::for(Type::string())`, `Pipeline::for(Type::listOf(A::class))`, `Pipeline::for(Type::anyOf(A::class, B::class))` | `Pipeline<string, string, never>`, `Pipeline<list<A>, list<A>, never>`, `Pipeline<A\|B, A\|B, never>` |
| `->pipe($step)`, step returning `B\|E` | value `B`; errors grow by `E`, and by `BrokenPipe` unless the step declares it throws nothing (`#[NoThrow]`, `@throws void`) or is a pipeline |
| `->tee($action)` | value unchanged; errors grow by what the action returns, and by `BrokenPipe` unless it declares it throws nothing |
| `->pipeError($handler)`, taking `E`, returning `R\|F` | errors lose `E`, grow by `F` (and `BrokenPipe` unless it declares it throws nothing); the value grows by `R` |
| `Pipeline::choose(...)` | the pipelines' values; their errors, `NotAccepted` replaced by `NoneAccepted` |
| `Pipeline::each($p)` | `Pipeline<iterable<In>, list<Out>, Err>`: an array, a collection or a generator in, a list out |
| `Pipeline::all(['a' => $p, 'b' => $q])` | input: what every part takes (each gets the same input); value: the parts' values by name, `array{a: A, b: B}`; errors: the parts' |
| `Pipeline::validateAll(['a' => $p, 'b' => $q])` | value: the same; errors: `Invalid<the parts' errors>` (none when no part gives a domain error), a part's `BrokenPipe` as it is |
| `Pipeline::validateEach($p)` | `Pipeline<iterable<In>, list<Out>, Invalid<Err>\|BrokenPipe>` |
| a class named (`->pipe(SaveUser::class)`, `Pipeline::choose(Greet::class)`) | as its object; a class making a pipeline as that pipeline (see [Steps named by class](by-class.md#phpstan)) |
| a step, tee or handler declaring a generator yielding effects (`\Generator<int, Confirm\|Progress, mixed, B\|E>`) | as one returning `B\|E`: what the run gives for a step marked `#[Effects]` (see [Steps that yield effects](effects.md)) |

A step's return type is the source of everything: write it (`User|UserNotFound`). A step without
one is `mixed`, and the pipeline knows nothing after it.

A type PHP cannot write (`list<User>`, `array<string, int>`, `Invalid<InvalidField>`) is written in
PHPDoc, as usual: `@return list<User>` on the step, `@param list<User> $users` on the next one.
PHPStan types the pipeline with it, and the pipeline's description (what the viewer shows) reads
it too. A domain error must be in the native type as well (`array|UserNotFound` natively,
`list<User>|UserNotFound` in PHPDoc), as PHP requires for a returned object anyway.

## What it checks

### Every error handled

Not a rule of its own: declare the pipeline at the edge `Pipeline<…, …, never>` and PHPStan's own
type check reports a pipeline that can still end with an error (see
[Getting started](getting-started.md)).

### The parts of all and validateAll

The parts are given by name (`['name' => $p, 'stock' => $q]`): a part without a name is reported
("expects non-empty-array<string, …>"). Their values go on by name, as an array shape PHPStan
knows, so the step after is checked like any step:

```php
<?php

declare(strict_types=1);

// PHPStan: Offset 'label' does not exist on array{name: string, stock: int}.

use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Item
{
    public function __construct(public string $name, public int $stock)
    {
    }
}

$describe = Pipeline::all([
    'name' => Pipeline::for(Item::class)->pipe(static fn (Item $i): string => $i->name),
    'stock' => Pipeline::for(Item::class)->pipe(static fn (Item $i): int => $i->stock),
])->pipe(static fn (array $values): string => "{$values['name']}: {$values['label']}");
```

Values spread into a constructor (`new Item(...$values)`) are checked the same way: a name its
parameters do not have, or one missing, is reported by PHPStan itself.

### Every claim to throw nothing

Code declares it throws nothing with `#[NoThrow]` or with PHPStan's own `/** @throws void */`, on a
class, an `__invoke`, a function, a closure or an arrow function; both mean the same to the types,
the checks and the runtime. Such a body must not throw, nor call code that does not say it throws
nothing:

- an explicit `throw`, or a call whose `@throws` (or PHP's own stubs) name an exception, is
  reported: `intdiv()`, `/` and `%` by what may be zero, `json_decode()` with the throw flag,
  date parsing;
- a call into code that is neither `#[NoThrow]` nor `@throws void` is reported (a function, a
  method, a constructor, an invokable object);
- PHP's built-in functions are trusted: their stubs name what they really throw;
- an exception caught in the body (`catch (\Throwable)`) is not thrown.

```php
<?php

declare(strict_types=1);

// PHPStan: is #[NoThrow] but throws DivisionByZeroError.

use Tkotosz\NoThrow\NoThrow;

require 'vendor/autoload.php';

final class Share
{
    #[NoThrow]
    public function __invoke(int $people): int
    {
        return intdiv(100, $people);
    }
}
```

### Every step that yields effects is marked

A step, tee or handler declaring a generator that yields effects must be marked `#[Effects]`, and a
callable marked so must declare one (`turnout.effects`). The run drives only a marked step; a
generator yielding effects without the mark would be a value, its code never run. The types read
the generator as what it returns, so this check is what keeps the two together.

## The setting

The settings are `tkotosz/phpstan-no-throw`'s:

```yaml
parameters:
    noThrow:
        attributes: []        # more attributes that declare code throws nothing, beside @throws void and #[NoThrow]
        trustBuiltins: true   # such code may call PHP's built-in functions
```

Another attribute listed counts for the types and the checks; the runtime only reads `#[NoThrow]`
and `@throws void`, so for steps use those.

## Limits

- **A step returning an interface** (`ResponseInterface`): what it gives is a value. A class
  implementing both that interface and `DomainError` could exist, and at run time such an object
  goes on the error track; PHPStan takes it for a value. Keep domain errors classes of their own.

- **A step taking only part of a union** (`Taken` after `Taken|Down`) is reported from level 7,
  where PHPStan reports partially wrong union types; at level 6 it is not.
- **PHPDoc on an arrow function is not read** by PHPStan: a handler reading what an `Invalid`
  holds (`@param Invalid<Problem> $invalid`) is a function or a method.
- **A marked arrow function may not call anything** (nor `new`, `throw`, divide): PHPStan does
  not say which call in an arrow function may throw. Use a closure or a method for more.
- **A marked body may not call a closure value**: what the closure calls cannot be checked from
  where it is called. Use a method declaring it throws nothing.
