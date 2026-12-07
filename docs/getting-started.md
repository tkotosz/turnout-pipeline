# Getting started

## Install

The library needs PHP 8.4 or newer. It is not published yet: add it to an application as a path
repository (or from its repository) and require it.

```sh
composer config repositories.pipeline path ../pipeline
composer require pipeline/pipeline:@dev
```

## The PHPStan extension

Most of what the library gives is checked by PHPStan: which errors a pipeline can end with,
whether every one is handled, whether a step that says it does not throw really does not. That
takes the library's PHPStan extension, installed for development as PHPStan is:

```sh
composer require --dev pipeline/phpstan-extension
```

It brings the two general PHPStan extensions it builds on, `pipeline/phpstan-utility-types` and
`pipeline/phpstan-no-throw`. With `phpstan/extension-installer` all three are picked up by
themselves; otherwise include them in your `phpstan.neon`:

```yaml
includes:
    - vendor/pipeline/phpstan-utility-types/extension.neon
    - vendor/pipeline/phpstan-no-throw/extension.neon
    - vendor/pipeline/phpstan-extension/extension.neon
```

Run PHPStan at level 6 or higher (the examples here are checked at level max).

## A first pipeline

A pipeline starts from the class of what it takes, and steps are added one after another. A step
is any callable taking one value: it returns the next value, or a **domain error**, an object
implementing `DomainError`, returned and never thrown.

```php
<?php

declare(strict_types=1);

use Pipeline\DomainError;
use Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class SignUp
{
    public function __construct(public string $email)
    {
    }
}

final readonly class InvalidEmail implements DomainError
{
    public function __construct(public string $email)
    {
    }
}

$welcome = Pipeline::for(SignUp::class)
    ->pipe(static fn (SignUp $s): SignUp|InvalidEmail => str_contains($s->email, '@') ? $s : new InvalidEmail($s->email))
    ->pipe(static fn (SignUp $s): string => "Welcome, $s->email");

foreach (['ada@example.com', 'nope'] as $email) {
    $result = $welcome(new SignUp($email));
    echo match (true) {
        is_string($result) => $result,
        $result instanceof InvalidEmail => "Not an email: $result->email",
        default => 'Something broke',
    }, "\n";
}
```

```text
Welcome, ada@example.com
Not an email: nope
```

Running a pipeline gives the value it ends with, or the domain error. Once a step gives an error,
the steps after it are skipped: the error travels on the error track to the end, or to a handler
that takes it.

PHPStan knows this pipeline as `Pipeline<SignUp, string, InvalidEmail|BrokenPipe>`: it takes a
`SignUp`, gives a `string`, and can end with an `InvalidEmail`, or with a `BrokenPipe` (what an
exception thrown by a step becomes; see [Exceptions](exceptions.md)).

## Every error handled

At the edge of an application (a controller, a command), a pipeline should not end with an
error. Declare it `Pipeline<…, …, never>`: PHPStan then reports every error left.

```php
<?php

declare(strict_types=1);

// PHPStan: should return Pipeline\Pipeline<

use Pipeline\DomainError;
use Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class SignUp
{
    public function __construct(public string $email)
    {
    }
}

final readonly class InvalidEmail implements DomainError
{
}

/** @return Pipeline<SignUp, string, never> */
function welcome(): Pipeline
{
    return Pipeline::for(SignUp::class)
        ->pipe(static fn (SignUp $s): SignUp|InvalidEmail => str_contains($s->email, '@') ? $s : new InvalidEmail())
        ->pipe(static fn (SignUp $s): string => "Welcome, $s->email");
}
```

PHPStan reports that `welcome()` should return a pipeline that ends with no error, but returns
one that can end with `InvalidEmail` or `BrokenPipe`. **Error handlers** take errors off the
error track: `pipeError()` adds one, and its parameter's type says which errors it takes.

```php
<?php

declare(strict_types=1);

use Pipeline\BrokenPipe;
use Pipeline\DomainError;
use Pipeline\NoThrow;
use Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class SignUp
{
    public function __construct(public string $email)
    {
    }
}

final readonly class InvalidEmail implements DomainError
{
}

/** @return Pipeline<SignUp, string, never> */
function welcome(): Pipeline
{
    return Pipeline::for(SignUp::class)
        ->pipe(static fn (SignUp $s): SignUp|InvalidEmail => str_contains($s->email, '@') ? $s : new InvalidEmail())
        ->pipe(static fn (SignUp $s): string => "Welcome, $s->email")
        ->pipeError(static fn (InvalidEmail $e): string => 'That is not an email address.')
        ->pipeError(#[NoThrow] static function (BrokenPipe $e): string {
            return 'Something broke.';
        });
}

echo welcome()(new SignUp('nope')), "\n";
```

```text
That is not an email address.
```

The last handler takes `BrokenPipe` and is marked `#[NoThrow]`: an exception in it would
otherwise be a new `BrokenPipe`, with nothing after it to take it.

## Next

- [Concepts](concepts.md): the two tracks and every part, one by one.
- [Constructs](constructs.md): choosing between pipelines, lists, several pipelines on one input,
  validation that reports every problem at once.
- [The viewer](viewer.md): see your pipelines drawn.
