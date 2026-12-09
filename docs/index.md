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

```{toctree}
:maxdepth: 2

getting-started
concepts
constructs
by-class
exceptions
effects
phpstan
json
observing
describing
reference
fsharp
```

A whole application is in the demo repository (`turnout/demo`): routes chosen by `choose`, a
sign-up validated with `validateAll`, an import with `validateEach` and `each`, a comparison with
`all`, error handlers (one of them a pipeline), and every error handled.
