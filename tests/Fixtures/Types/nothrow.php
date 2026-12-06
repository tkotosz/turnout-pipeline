<?php

declare(strict_types=1);

namespace Pipeline\Tests\Fixtures\NoThrowTypes;

use Pipeline\Construct;
use Pipeline\DomainError;
use Pipeline\NoThrow;
use Pipeline\Pipeline;

use function PHPStan\Testing\assertType;

final class Request { public function __construct(public string $path) {} }
final class Response { #[NoThrow] public function __construct(public int $status) {} }
final class NotFound implements DomainError {}

final class Find { public function __invoke(Request $r): Request|NotFound { return $r->path === '' ? new NotFound() : $r; } }
#[NoThrow]
final class Answer { public function __invoke(Request $r): Response { return new Response(200); } }
final class AnswerToo { #[NoThrow] public function __invoke(Request $r): Response|NotFound { return $r->path === '' ? new NotFound() : new Response(200); } }

// a step that may throw adds BrokenPipe; a marked one (class, __invoke, closure) does not
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\BrokenPipe|Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>', Pipeline::for(Request::class)->pipe(new Find()));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\Tests\Fixtures\NoThrowTypes\Response, never>', Pipeline::for(Request::class)->pipe(new Answer()));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\Tests\Fixtures\NoThrowTypes\Response, Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>', Pipeline::for(Request::class)->pipe(new AnswerToo()));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, string, never>', Pipeline::for(Request::class)->pipe(#[NoThrow] static fn (Request $r): string => $r->path));
// a BrokenPipe already there stays
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\Tests\Fixtures\NoThrowTypes\Response, Pipeline\BrokenPipe|Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>', Pipeline::for(Request::class)->pipe(new Find())->pipe(new Answer()));
// a tee
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\BrokenPipe>', Pipeline::for(Request::class)->tee(static function (Request $r): void {}));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\Tests\Fixtures\NoThrowTypes\Request, never>', Pipeline::for(Request::class)->tee(#[NoThrow] static function (Request $r): void {}));
// a nested pipeline adds its errors, nothing of its own
$quiet = Pipeline::for(Request::class)->pipe(new Answer());
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\Tests\Fixtures\NoThrowTypes\Response, never>', Pipeline::for(Request::class)->pipe($quiet));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, Pipeline\Tests\Fixtures\NoThrowTypes\Response, Pipeline\BrokenPipe|Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>', Pipeline::for(Request::class)->pipe(Pipeline::for(Request::class)->pipe(new Find())->pipe(new Answer())));
// the combining function of an all, and of a validateAll
$both = Construct::all($quiet, $quiet);
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, int, Pipeline\BrokenPipe>', $both->into(static fn (Response $a, Response $b): int => $a->status + $b->status));
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, int, never>', $both->into(#[NoThrow] static fn (Response $a, Response $b): int => $a->status + $b->status));
$checked = Construct::validateAll(Pipeline::for(Request::class)->pipe(new AnswerToo()), $quiet);
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\NoThrowTypes\Request, int, Pipeline\Invalid<Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>>', $checked->into(#[NoThrow] static fn (Response $a, Response $b): int => $a->status + $b->status));

/** @return Pipeline<Request, Response, never> a pipeline of steps that do not throw needs no BrokenPipe handler */
function edge(): Pipeline
{
    return Pipeline::for(Request::class)->pipe(new AnswerToo())->pipeError(#[NoThrow] static function (NotFound $e): Response {
        return new Response(404);
    });
}
