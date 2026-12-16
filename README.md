# Turnout pipeline

[![License](https://poser.pugx.org/tkotosz/turnout-pipeline/license)](https://packagist.org/packages/tkotosz/turnout-pipeline)
[![Latest Stable Version](https://poser.pugx.org/tkotosz/turnout-pipeline/version)](https://packagist.org/packages/tkotosz/turnout-pipeline)
[![CI](https://github.com/tkotosz/turnout-pipeline/actions/workflows/ci.yml/badge.svg)](https://github.com/tkotosz/turnout-pipeline/actions/workflows/ci.yml)
[![Documentation](https://readthedocs.org/projects/turnout-pipeline/badge/?version=latest)](https://turnout-pipeline.readthedocs.io/)

`tkotosz/turnout-pipeline`: typed two-track pipelines for PHP. A flow is written by hand as a chain of small
steps: values travel on one track, domain errors on the other. PHPStan knows, for every pipeline, what it
takes, the value it gives and every error it can end with, and tells you when one is left
unhandled. Pipelines describe themselves, and record their runs, as JSON documents: a viewer
(to be released) draws them as railways, for learning the flows and for finding where an error
goes. It is the pipeline library of Turnout, and needs nothing else of it.

```php
<?php

declare(strict_types=1);

use Tkotosz\NoThrow\NoThrow;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

/** @return Pipeline<Order, string, never> every error handled: PHPStan checks it */
function checkout(): Pipeline
{
    return Pipeline::for(Order::class)
        ->pipe(CheckQuantity::create())
        ->pipe(CheckStock::create(['tea' => 5]))
        ->pipe(PriceOrder::create(centsEach: 250))
        ->pipeError(ExplainRefusal::create());
}

final readonly class Order
{
    #[NoThrow]
    public function __construct(public string $item, public int $quantity) {}
}

final readonly class EmptyOrder implements DomainError {}

final readonly class OutOfStock implements DomainError
{
    #[NoThrow]
    public function __construct(public string $item) {}
}

#[NoThrow]
final readonly class CheckQuantity
{
    public static function create(): self
    {
        return new self();
    }

    public function __invoke(Order $order): Order|EmptyOrder
    {
        return $order->quantity > 0 ? $order : new EmptyOrder();
    }
}

#[NoThrow]
final readonly class CheckStock
{
    /** @param array<string, int> $stock */
    private function __construct(private array $stock) {}

    /** @param array<string, int> $stock how many of each item is left */
    public static function create(array $stock): self
    {
        return new self($stock);
    }

    public function __invoke(Order $order): Order|OutOfStock
    {
        return ($this->stock[$order->item] ?? 0) >= $order->quantity ? $order : new OutOfStock($order->item);
    }
}

#[NoThrow]
final readonly class PriceOrder
{
    private function __construct(private int $centsEach) {}

    public static function create(int $centsEach): self
    {
        return new self($centsEach);
    }

    public function __invoke(Order $order): string
    {
        return sprintf('%d × %s: %.2f', $order->quantity, $order->item, $order->quantity * $this->centsEach / 100);
    }
}

#[NoThrow]
final readonly class ExplainRefusal
{
    public static function create(): self
    {
        return new self();
    }

    public function __invoke(EmptyOrder|OutOfStock $refusal): string
    {
        return match (true) {
            $refusal instanceof EmptyOrder => 'Refused: the order is empty',
            $refusal instanceof OutOfStock => "Refused: not enough $refusal->item",
        };
    }
}

echo checkout()(new Order('tea', 3)), "\n";
echo checkout()(new Order('tea', 0)), "\n";
echo checkout()(new Order('tea', 9)), "\n";
```

```text
3 × tea: 7.50
Refused: the order is empty
Refused: not enough tea
```

Each step is a small invokable class, and the flow reads as the list of them. Leave out the
`pipeError()` and PHPStan says which errors are left:

```text
Function checkout() should return Turnout\Pipeline\Pipeline<Order, string, never> but returns
Turnout\Pipeline\Pipeline<Order, string, EmptyOrder|OutOfStock>.
```

## Inspired by

Railway-oriented programming, from Scott Wlaschin's talk and article
[Railway Oriented Programming](https://fsharpforfunandprofit.com/rop/) (F# for Fun and Profit):
functions with two tracks, composed so that the error track runs past the steps to where errors
are handled. [Where it comes from](docs/fsharp.md) maps the library's names to the F# ones.

## The guide

The guide is on [Read the Docs](https://turnout-pipeline.readthedocs.io/); its pages are also in `docs/`:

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
  `#[Effects]`, `Ask::for()`, answers, answers of a part of a pipeline (`answering`), stopping a
  step (`Stop`), tests and traces.
- [PHPStan](docs/phpstan.md): what the extension types and checks, its setting, its limits.
- [Pipelines and runs as JSON](docs/json.md): a pipeline's document and a run's, for a viewer.
- [Observing runs](docs/observing.md): `Observer` and `run()`, and `ObservesRuns` for a run as a
  whole.
- [Describing pipelines](docs/describing.md): `describe()`, and a class on its own
  (`ComponentDescription`).
- [Reference](docs/reference.md): every public class and method.
- [Where it comes from](docs/fsharp.md): railway-oriented programming, and the names it uses.

A whole application built with it is in the Turnout demo (to be published): routes chosen by `choose`, a
sign-up validated with `validateAll`, an import with `validateEach` and `each`, a comparison with
`all`, error handlers (one of them a pipeline), and every error handled.

## Developing it

```sh
composer install
vendor/bin/phpunit            # runtime, the docs' code, and PHPStan on tests/Fixtures
vendor/bin/phpstan analyse    # level max
vendor/bin/phpcs              # code style (PSR-12, classes imported with use); vendor/bin/phpcbf fixes it
```

`tests/Fixtures` holds files PHPStan analyses in the tests: `Types` asserts the types of
pipelines (`assertType()`), `Rules` and `Edge` hold the mistakes that must be reported. Every
PHP block of this README and of `docs/` is run and analysed by `tests/DocsTest.php`; a text
block right after one is what it prints.

## License

MIT, see `LICENSE`.
