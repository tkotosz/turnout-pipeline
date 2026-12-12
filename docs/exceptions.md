# Exceptions

## The rule

**Every exception becomes a `BrokenPipe`**, from a step, a tee or an
error handler, **except in code declaring it throws nothing**: marked `#[NoThrow]`, or with
PHPStan's own `/** @throws void */` (the two mean the same). A `BrokenPipe` is a domain error like any
other: it holds the exception (`$e->exception`), where it was thrown (`$e->step`) and the step's
name if it was given one (`$e->name`), travels on the error track, and is handled by a handler that takes it.

So nothing a pipeline runs can crash the run, and the types say so: every step not marked
`#[NoThrow]` adds `BrokenPipe` to the pipeline's errors. An application handles it once, at the
edge (an HTTP 500, a failed job).

```php
<?php

declare(strict_types=1);

use RuntimeException;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Upload
{
    public function __construct(public string $path)
    {
    }
}

$store = Pipeline::for(Upload::class)
    ->pipe(static function (Upload $u): string {
        if (!str_starts_with($u->path, '/tmp/')) {
            throw new RuntimeException("cannot write $u->path");
        }

        return "stored $u->path";
    })
    ->pipeError(#[NoThrow] static function (BrokenPipe $e): string {
        return 'failed: ' . $e->exception->getMessage();
    });

echo $store(new Upload('/tmp/a.png')), "\n", $store(new Upload('/etc/a.png')), "\n";
```

```text
stored /tmp/a.png
failed: cannot write /etc/a.png
```

## The last handler

A handler that throws gives a `BrokenPipe` too, for the handlers after it. So the handler that
takes `BrokenPipe` at the edge is marked `#[NoThrow]`: otherwise its own exception would be a new
`BrokenPipe`, with nothing after it to take it, and PHPStan would report that the pipeline is not
`never`.

## #[NoThrow]

`Tkotosz\NoThrow\NoThrow` (the package `tkotosz/no-throw`, which the library requires) marks a
callable that does not throw: on a class, its `__invoke`, a method,
a function, a closure or an arrow function.

- **Types**: a marked step or tee adds no `BrokenPipe`; a marked handler
  adds none either.
- **Checked**: the library's PHPStan rules report a marked body that throws, or calls code that
  does not say it throws nothing (see [PHPStan](phpstan.md)).
- **At runtime**: if a marked callable throws after all (the claim was wrong), the exception is
  not turned into a `BrokenPipe`: the run stops and it is thrown to the caller, so the types
  never say less than what happened.

What no check sees: a `TypeError` from untyped data, and fatal errors (memory, time), which no
`catch` sees either.

## The intended style

What can go wrong is part of the domain: return it as a domain error, and mark the callable.
`BrokenPipe` is then left for what nobody expected.

```php
<?php

declare(strict_types=1);

use RuntimeException;
use Throwable;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Event
{
    #[NoThrow]
    public function __construct(public string $what)
    {
    }
}

final readonly class LogUnavailable implements DomainError
{
    #[NoThrow]
    public function __construct(public Event $event, public string $why)
    {
    }
}

final class Log
{
    public function __construct(private bool $working)
    {
    }

    public function write(string $line): void
    {
        if (!$this->working) {
            throw new RuntimeException('disk full');
        }
    }
}

/** Writes the event to the log; a log that cannot be written is returned, not thrown. */
final readonly class LogEvent
{
    public function __construct(private Log $log)
    {
    }

    #[NoThrow]
    public function __invoke(Event $event): ?LogUnavailable
    {
        try {
            $this->log->write($event->what);
        } catch (Throwable $failure) {
            return new LogUnavailable($event, $failure->getMessage());
        }

        return null;
    }
}

$record = static fn (Log $log): Pipeline => Pipeline::for(Event::class)
    ->tee(new LogEvent($log))
    ->pipe(#[NoThrow] static fn (Event $e): string => "recorded $e->what")
    ->pipeError(#[NoThrow] static fn (LogUnavailable $e): string => "recorded {$e->event->what}, not logged ($e->why)")
    ->pipeError(#[NoThrow] static fn (BrokenPipe $e): string => 'broken');

echo $record(new Log(true))(new Event('sign-up')), "\n", $record(new Log(false))(new Event('sign-up')), "\n";
```

```text
recorded sign-up
recorded sign-up, not logged (disk full)
```

`LogEvent` catches its log's failure and returns it: PHPStan accepts its `#[NoThrow]` (a
`catch (Throwable)` clears what the `try` could throw), `LogUnavailable` is in the types, and the
flow decides what it means (here: carry on). In a viewer it is a named error on
the rail, not a `⚡ BrokenPipe`.
