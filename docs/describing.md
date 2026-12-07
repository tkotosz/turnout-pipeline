# Describing pipelines

What a pipeline is (its stages, their types, what they hold), as plain objects and as data: what
the [viewer](viewer.md) draws, and what other tools can read.

## describe()

`$pipeline->describe()` gives a `PipelineDescription`: its `name`, `inputType` (the type it takes)
and `steps`, each a `StepDescription`:

- `kind`: `step`, `tee`, `handler`, `pipeline`, `choose`, `all`, `each`, `validateAll`,
  `validateEach`;
- `label`: its class, its function, or `closure at File.php:12`;
- `inputType` and `outputType`: its parameter and return types, as written (in PHPDoc when there,
  such as `list<User>`);
- `holds`: the pipelines it holds (a nested pipeline, the choices, the parts, the item pipeline);
- `noThrow`: whether it declares it throws nothing (`#[NoThrow]`, `@throws void`);
- `name`: the name it was given (`pipe($fn, 'Price the order')`), or null.

```php
<?php

declare(strict_types=1);

use Turnout\Construct;
use Turnout\NotAccepted;
use Turnout\Pipeline;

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
$app = Pipeline::for(Request::class, 'App')->pipe(Construct::choose($home));

function show(\Turnout\Description\PipelineDescription $pipeline, string $indent = ''): void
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

- `Turnout\Picture\Export::of($pipeline->describe())` gives it as the viewer reads it (an array,
  for JSON): each stage's value types and domain errors listed apart, where each error goes, and
  whether an exception can come out of it. `vendor/bin/turnout export` prints the pipelines of a
  `pipelines.php` this way.
- `Turnout\Picture\Mermaid::of($pipeline->describe())` gives it as a Mermaid flowchart, for a
  page or a README.
