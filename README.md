# Turnout pipeline

`turnout/pipeline`: typed two-track pipelines for PHP. A flow is written by hand as a chain of small
steps: values travel on one track, domain errors on the other. PHPStan knows, for every pipeline, what it
takes, the value it gives and every error it can end with, and tells you when one is left
unhandled. A viewer draws the flows as railways, for learning them and for finding where an
error goes.

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\DomainError;
use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Order
{
    public function __construct(public int $quantity)
    {
    }
}

final readonly class Total
{
    #[NoThrow]
    public function __construct(public int $cents)
    {
    }
}

final readonly class EmptyOrder implements DomainError
{
}

/** @return Pipeline<Order, Total, never> every error handled: PHPStan checks it */
function checkout(): Pipeline
{
    return Pipeline::for(Order::class)
        ->pipe(#[NoThrow] static function (Order $order): Order|EmptyOrder {
            return $order->quantity > 0 ? $order : new EmptyOrder();
        })
        ->pipe(#[NoThrow] static function (Order $order): Total {
            return new Total($order->quantity * 250);
        })
        ->pipeError(#[NoThrow] static function (EmptyOrder $e): Total {
            return new Total(0);
        });
}

echo checkout()(new Order(3))->cents, ' ', checkout()(new Order(0))->cents, "\n";
```

```text
750 0
```

## The guide

- [Getting started](docs/getting-started.md): install, the PHPStan extension, a first pipeline,
  a pipeline from any value.
- [Concepts](docs/concepts.md): what is what. The two tracks, steps, domain errors, handlers,
  `BrokenPipe`, a pipeline's three types.
- [Constructs](docs/constructs.md): `tee`, nesting, a pipeline as a handler, `choose`, `each`,
  `all`, `validateAll`, `validateEach`, and which one for which job.
- [Steps named by class](docs/by-class.md): `->pipe(SaveUser::class)`, the objects made later by
  `resolve()` (a container), and what that changes.
- [Exceptions](docs/exceptions.md): every exception becomes a `BrokenPipe`, except in code
  marked `#[NoThrow]`.
- [Steps that yield effects](docs/effects.md): progress and questions in the middle of a step,
  `#[Effects]`, `Ask::for()`, answers, stopping a step (`Stop`), tests and traces.
- [PHPStan](docs/phpstan.md): what the extension types and checks, its setting, its limits.
- [Pipelines and runs as JSON](docs/json.md): a pipeline's document and a run's, for a viewer.
- [Observing runs](docs/observing.md): `Observer` and `run()`.
- [Describing pipelines](docs/describing.md): `describe()`.
- [Reference](docs/reference.md): every public class and method.
- [Where it comes from](docs/fsharp.md): railway-oriented programming, and the names it uses.

A whole application is in the demo repository (`turnout/demo`): routes chosen by `choose`, a
sign-up validated with `validateAll`, an import with `validateEach` and `each`, a comparison with
`all`, error handlers (one of them a pipeline), and every error handled.

## Developing it

```sh
composer install
vendor/bin/phpunit            # runtime, the docs' code, and PHPStan on tests/Fixtures
vendor/bin/phpstan analyse    # level max
```

`tests/Fixtures` holds files PHPStan analyses in the tests: `Types` asserts the types of
pipelines (`assertType()`), `Rules` and `Edge` hold the mistakes that must be reported. Every
PHP block of this README and of `docs/` is run and analysed by `tests/DocsTest.php`; a text
block right after one is what it prints.

## License

MIT, see `LICENSE`.
