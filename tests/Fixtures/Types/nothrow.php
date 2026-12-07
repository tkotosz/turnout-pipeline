<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\NoThrowTypes;

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\NoThrow;
use Turnout\Pipeline\Pipeline;

use function PHPStan\Testing\assertType;

final class Request { public function __construct(public string $path) {} }
final class Response { #[NoThrow] public function __construct(public int $status) {} }
final class NotFound implements DomainError {}

final class Find { public function __invoke(Request $r): Request|NotFound { return $r->path === '' ? new NotFound() : $r; } }
#[NoThrow]
final class Answer { public function __invoke(Request $r): Response { return new Response(200); } }
final class AnswerToo { #[NoThrow] public function __invoke(Request $r): Response|NotFound { return $r->path === '' ? new NotFound() : new Response(200); } }

// a step that may throw adds BrokenPipe; a marked one (class, __invoke, closure) does not
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>', Pipeline::for(Request::class)->pipe(new Find()));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Response, *NEVER*>', Pipeline::for(Request::class)->pipe(new Answer()));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Response, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>', Pipeline::for(Request::class)->pipe(new AnswerToo()));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, string, *NEVER*>', Pipeline::for(Request::class)->pipe(#[NoThrow] static fn (Request $r): string => $r->path));
// a BrokenPipe already there stays
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Response, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>', Pipeline::for(Request::class)->pipe(new Find())->pipe(new Answer()));
// a tee
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\BrokenPipe>', Pipeline::for(Request::class)->tee(static function (Request $r): void {}));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, *NEVER*>', Pipeline::for(Request::class)->tee(#[NoThrow] static function (Request $r): void {}));
// a nested pipeline adds its errors, nothing of its own
$quiet = Pipeline::for(Request::class)->pipe(new Answer());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Response, *NEVER*>', Pipeline::for(Request::class)->pipe($quiet));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Request, Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\Response, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\NoThrowTypes\NotFound>', Pipeline::for(Request::class)->pipe(Pipeline::for(Request::class)->pipe(new Find())->pipe(new Answer())));
// all and validateAll add nothing of their own: the parts' errors only (none for validateAll's
// Invalid when no part gives a domain error); the step after them is a step like any other
$both = Pipeline::all(['a' => $quiet, 'b' => $quiet]);
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Request, array{a: Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Response, b: Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Response}, *NEVER*>', $both);
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Request, int, Turnout\\Pipeline\\BrokenPipe>', $both->pipe(static fn (array $r): int => $r['a']->status + $r['b']->status));
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Request, int, *NEVER*>', $both->pipe(#[NoThrow] static fn (array $r): int => $r['a']->status + $r['b']->status));
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Request, array{found: Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Response, quiet: Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Response}, Turnout\\Pipeline\\Invalid<Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\NotFound>>', Pipeline::validateAll(['found' => Pipeline::for(Request::class)->pipe(new AnswerToo()), 'quiet' => $quiet]));
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Request, array{quiet: Turnout\\Pipeline\\Tests\\Fixtures\\NoThrowTypes\\Response}, *NEVER*>', Pipeline::validateAll(['quiet' => $quiet]));

/** @return Pipeline<Request, Response, never> a pipeline of steps that do not throw needs no BrokenPipe handler */
function edge(): Pipeline
{
    return Pipeline::for(Request::class)->pipe(new AnswerToo())->pipeError(#[NoThrow] static function (NotFound $e): Response {
        return new Response(404);
    });
}
