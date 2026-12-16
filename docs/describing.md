# Describing pipelines

What a pipeline is (its stages, their types, what they hold), as plain objects and as data: what
a viewer draws ([as JSON](json.md)), and what other tools can read.

## describe()

`$pipeline->describe()` gives a `PipelineDescription`: its `name`, `inputType` (the type it takes)
and `steps`; for a pipeline a class made (a class named, or an object, whose `__invoke()` returns
it), `madeBy` (that class), `file` and `line` (where its `__invoke()` is written), null otherwise.
Each step is a `StepDescription`:

- `kind`: `step`, `tee`, `handler`, `pipeline`, `choose`, `all`, `each`, `validateAll`,
  `validateEach`;
- `label`: its class (its full name), its function, or `closure at File.php:12`;
- `inputType` and `outputType`: its parameter and return types, as written (in PHPDoc when there,
  such as `list<User>`). A step implementing `Description\TypedOutput` says what it gives itself
  (`outputType(): string`): a generic class whose type parameters only its object knows, such as
  a route reading its parameters from its pattern (`Matched<array{id: int}>`, where its
  `__invoke()` says `Matched<TParams>`);
- `holds`: the pipelines it holds (a nested pipeline, the choices, the parts, the item pipeline);
- `noThrow`: whether it declares it throws nothing (`#[NoThrow]`, `@throws void`);
- `templates`: the template types its PHPDoc declares (`@template T`), which its types as
  written may use;
- `name`: the name it was given (`pipe($fn, 'Price the order')`); for an object step given none,
  the name it gives itself with `__toString()` (a route's `GET /users/{name}`); or null;
- `file` and `line`: where it is written (its `__invoke()`, method, function or closure; for a
  pipeline a class makes, that class's `__invoke()`), the file as PHP knows it; null for a
  pipeline given as an object, and a construct. The export makes the file relative.

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\Description\PipelineDescription;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Request
{
    public function __construct(public string $path)
    {
    }
}

$home = Pipeline::for(Request::class, 'Home')
    ->pipe(static fn (Request $r): Request|NotAccepted => $r->path === '/' ? $r : new NotAccepted(), 'Only /')
    ->pipe(static fn (Request $r): string => 'welcome', 'Welcome');
$app = Pipeline::for(Request::class, 'App')->pipe(Pipeline::choose($home));

function show(PipelineDescription $pipeline, string $indent = ''): void
{
    foreach ($pipeline->steps as $step) {
        echo $indent, $step->kind, ': ', $step->name ?? $step->label, "\n";
        foreach ($step->holds as $held) {
            show($held, "$indent  ");
        }
    }
}

show($app->describe());
```

```text
pipeline: choose
  choose: choose
    step: Only /
    step: Welcome
```

## As data

`Turnout\Pipeline\Export\PipelineExport::of($pipeline->describe())` gives it as plain data for
JSON, with both tracks worked out: each stage's value types and domain errors listed apart, where
each error goes, and whether an exception can come out of it. See
[Pipelines and runs as JSON](json.md).

## A class on its own

`Description\ComponentDescription::of(PriceOrder::class)` describes a class before any pipeline
names it: what a tool planning pipelines lists as the parts a project has. It is read as a step
named by class is, and nothing is made (no object, no dependency asked for). Its `kind`:

- `component`: its `__invoke()` is a step, a tee or a handler. `inputType` and `outputType` (the
  value and the domain errors together) as written, `noThrow`, `effects` and `templates`, as a
  `StepDescription`'s.
- `pipeline`: its `__invoke()` takes nothing and returns a `Pipeline` (it makes one). What it
  makes is read from its declared `@return Pipeline<In, Out, Errors>`, the type PHPStan checks
  against the pipeline it makes: `inputType` is `In`, `outputType` is `Out|Errors` without
  `BrokenPipe`, and `noThrow` is true when `Errors` names no `BrokenPipe`. Without that PHPDoc,
  it takes and gives `mixed`.

Both have the `class`, and `file` and `line` of its `__invoke()`. A name of no class, or of one
without `__invoke()`, is an `InvalidArgumentException`.

`Export\ComponentExport::of($component, $projectRoot)` gives it as plain data for JSON, in the
words of a stage of a [pipeline's document](json.md): `kind`, `title` (its short name), `detail`
(its full name), `file` and `line`, `inputType`, `value` and `errors` apart, `breaks` (whether a
`BrokenPipe` can come out of it), `effects` and `templates` when it has them, and its own `types`
table for the classes it takes, gives and yields. It is not a document: no format, no schema.

```php
<?php

declare(strict_types=1);

use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\Description\ComponentDescription;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Export\ComponentExport;
use Turnout\Pipeline\Pipeline;

require 'vendor/autoload.php';

final readonly class Order
{
    public function __construct(public int $items, public int $inStock)
    {
    }
}

final readonly class Priced
{
    public function __construct(public int $total)
    {
    }
}

final readonly class NoItems implements DomainError
{
}

final readonly class OutOfStock implements DomainError
{
}

final class PriceOrder
{
    public function __invoke(Order $order): Priced|NoItems|OutOfStock
    {
        return match (true) {
            $order->items === 0 => new NoItems(),
            $order->items > $order->inStock => new OutOfStock(),
            default => new Priced($order->items * 10),
        };
    }
}

final class Checkout
{
    /** @return Pipeline<Order, Priced, NoItems|OutOfStock|BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Order::class, 'Checkout')->pipe(PriceOrder::class);
    }
}

foreach ([PriceOrder::class, Checkout::class] as $class) {
    $component = ComponentExport::of(ComponentDescription::of($class));
    echo $component['kind'], ' ', $component['title'], ': ', $component['inputType'], ' → ',
        implode('|', $component['value']), ', errors ', implode('|', $component['errors']),
        $component['breaks'] ? ', may break' : '', "\n";
}
```

```text
component PriceOrder: Order → Priced, errors NoItems|OutOfStock, may break
pipeline Checkout: Order → Priced, errors NoItems|OutOfStock, may break
```
