# Steps named by class

A step, an action, a handler or a pipeline can be named by its class instead of given as an
object: `->pipe(SaveUser::class)`. The pipeline holds the class until it is resolved: given
something that makes the objects, usually a dependency injection container. The flow stays written
out, step by step; what each step needs to be made is the container's business, not the
pipeline's. An interface can be named too (`->pipe(SendsWelcome::class)`): the resolver gives the
class implementing it, as a container bound to it does.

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

final readonly class Greeting
{
    public function __construct(public string $text)
    {
    }
}

final class IsGreet
{
    public function __invoke(Command $c): Command|NotAccepted
    {
        return $c->name === 'greet' ? $c : new NotAccepted('not greet');
    }
}

/** A step that needs something to be made: the greeting. */
final readonly class SayGreeting
{
    public function __construct(private Greeting $greeting)
    {
    }

    public function __invoke(Command $c): string
    {
        return $this->greeting->text;
    }
}

/** The greet command's pipeline, its steps named by class. */
final class Greet
{
    /** @return Pipeline<Command, string, NotAccepted|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Command::class, 'Greet')
            ->pipe(IsGreet::class)
            ->pipe(SayGreeting::class);
    }
}

$cli = Pipeline::for(Command::class)
    ->pipe(Pipeline::choose(Greet::class))
    ->pipeError(static fn (NoneAccepted $e): string => 'Unknown command.')
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'Something broke.');

echo count($cli->unresolved()), " class to resolve (Greet)\n";

// what makes the objects: here by hand; in an application, its container
$cli = $cli->resolve(static fn (string $class): object => match ($class) {
    SayGreeting::class => new SayGreeting(new Greeting('Hello!')),
    default => new $class(),
});

echo $cli(new Command('greet')), ' ', $cli(new Command('dance')), "\n";
```

```text
1 class to resolve (Greet)
Hello! Unknown command.
```

## Where a class goes

Everywhere a step or a pipeline goes:

- `pipe()`, `tee()`, `pipeError()`: a class whose `__invoke()` is the step, the action or the
  handler (a handler takes the errors its parameter names, as an object would).
- `choose()`, `each()`, `validateEach()`, and the parts of `all()` and `validateAll()`: a class
  that **makes** a pipeline.

A class makes a pipeline when its `__invoke()` takes nothing and returns a `Pipeline`, like `Greet`
above. Named by class, such a class stands for the pipeline it makes wherever it goes, where a step
goes too: `->pipeError(AnswerConflict::class)` adds the pipeline `AnswerConflict` makes as the
handler. (Given as an object, a class like that is only called where a pipeline goes: elsewhere
any callable is a step, so there it is called by hand, `->pipeError(($answerConflict)())`.)

Objects and closures go beside class names, as before: a step without anything to be made can
stay `new CheckName()`.

A class that does not exist, has no `__invoke()`, or makes no pipeline where one goes is an
`\InvalidArgumentException` at once, naming it; PHPStan reports it where it is written.

## Resolving

`->resolve(callable $resolver)` gives the same pipeline, ready to run: every class it names
replaced by the object the resolver gives for it, every class that makes a pipeline by that
pipeline, resolved in turn (a pipeline made can name classes too). The types, the name and the
picture are those of the pipeline built from the objects.

- The resolver takes a class name and gives its object: a container's `get()`, or
  `fn (string $class): object => new $class()` when no class needs anything. It is asked once for
  each class, however often the pipeline names it.
- An object of another class than the one named is an `\InvalidArgumentException`, with one
  exception: for a class named where a pipeline goes (a class that makes one), the resolver may
  give a pipeline instead, which then stands in for the one the class makes. A test uses it to run
  an endpoint with a stand-in for its use case. A step, an action or a handler named by class is
  always the object of its class.
- A pipeline naming no class is given back as it is.
- `->unresolved()` lists the classes still to be resolved, each once, in the order named
  (empty for a pipeline built from objects, or resolved). The pipelines classes make are not known
  before they are made, so the classes those name are listed only once made.

A pipeline naming classes not resolved yet does not run: running it is a `\LogicException`
naming them ("words: Shout, LengthOf are named by class: resolve() the pipeline first"). It is a
mistake, like a missing dependency, so it is not a domain error, and it leaves even where the
pipeline declares it throws nothing. Resolve once, where the pipeline is built for use (an
application does it when it starts), and every run after that is as before.

## Describing

An unresolved pipeline can be described (`->describe()`): a step named by class is read from its
class, its name, types and `#[NoThrow]` as for its object. What a class makes is not known before
it is made: it shows as a pipeline named after the class, taking `mixed`. Resolved, the
description is the one of the pipeline built from objects.

## PHPStan

The library's extension (see [PHPStan](phpstan.md)) reads a class name as its object:
`->pipe(SaveUser::class)` is typed as `->pipe(<a SaveUser>)`, and a class that makes a pipeline
as the pipeline its `__invoke()` returns (its `@return Pipeline<…>`). The pipeline's types are the
same as with objects, and so are the mistakes reported: a step taking something else than what
the pipeline gives, say. Mistakes only a class name can make
are reported as `turnout.className`: a class with no `__invoke()`, or one that makes no pipeline
where a pipeline goes.

Without the extension, PHPStan cannot read a class name as a step: it reports that it cannot
infer the call's template types, and types what follows as `mixed`.
