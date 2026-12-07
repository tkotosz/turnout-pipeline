<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Edge;

use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\NoThrow;
use Turnout\Pipeline\Pipeline;

final class Request { public string $id = ''; }
final class Response {}
final class Missing implements DomainError {}
final class Find { public function __invoke(Request $r): Response|Missing { return $r->id === '' ? new Missing() : new Response(); } }

/** @param Pipeline<Request, Response, never> $app */
function serve(Pipeline $app): void
{
}

$app = Pipeline::for(Request::class)->pipe(new Find());
serve($app);                                                                            // errors left: reported
serve($app->pipeError(static fn (Missing|BrokenPipe $e): Response => new Response()));  // the handler may throw: reported
serve($app->pipeError(#[NoThrow] static function (Missing|BrokenPipe $e): Response {  // all handled, and the handler throws nothing: fine
    return new Response();
}));
