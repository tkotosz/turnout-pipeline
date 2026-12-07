<?php

declare(strict_types=1);

// Writes the docs' code to var/docs/: every snippet, the pipelines the docs draw, the screenshots
// to take (the viewer's `npm run e2e -- --docs` runs this first).

require __DIR__ . '/../vendor/autoload.php';

Turnout\Pipeline\Tests\Docs\Snippets::write();
