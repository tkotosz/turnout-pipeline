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
