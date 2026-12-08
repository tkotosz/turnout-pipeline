<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Types;

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\NoThrow;
use Turnout\Pipeline\NotAccepted;
use Turnout\Pipeline\Pipeline;

use function PHPStan\Testing\assertType;

final class Request { public string $path = ''; }
final class Response {}
final class User {}
final class Orders {}
final class UserWithOrders { public function __construct(public User $user, public Orders $orders) {} }
final class InvalidRequest implements DomainError {}
final class Taken implements DomainError {}
final class Down implements DomainError {}

final class Parse { public function __invoke(Request $r): User|InvalidRequest { return $r->path === '' ? new InvalidRequest() : new User(); } }
final class Save { public function __invoke(User $u): User|Taken|Down { return match (random_int(0, 2)) { 0 => new Taken(), 1 => new Down(), default => $u }; } }
final class Respond { public function __invoke(User $u): Response { return new Response(); } }

$start = Pipeline::for(Request::class);
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\Request, never>', $start);

$parsed = $start->pipe(new Parse());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\User, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest>', $parsed);

$saved = $parsed->pipe(new Save())->pipe(new Respond());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\Response, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Down|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest|Turnout\Pipeline\Tests\Fixtures\Types\Taken>', $saved);

$handled = $saved
    ->pipeError(static fn (Taken $e): Response => new Response())
    ->pipeError(static fn (InvalidRequest|Down $e): Response|Taken => $e instanceof Down ? new Taken() : new Response());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\Response, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Taken>', $handled);

// the last handler not marked NoThrow: its own exception may give a new BrokenPipe
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\Response, Turnout\Pipeline\BrokenPipe>', $handled->pipeError(static fn (Taken|\Turnout\Pipeline\BrokenPipe $e): Response => new Response()));
$all = $handled->pipeError(#[NoThrow] static function (Taken|\Turnout\Pipeline\BrokenPipe $e): Response {
    return new Response();
});
// no error left: an empty union, which PHPStan prints *NEVER* (accepted wherever `never` is required)
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\Response, *NEVER*>', $all);
assertType('Turnout\Pipeline\Tests\Fixtures\Types\Response', $all(new Request()));

$guarded = Pipeline::for(Request::class)
    ->pipe(static fn (Request $r): Request|NotAccepted => $r->path === '' ? new NotAccepted() : $r)
    ->pipe(new Parse());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\User, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\NoneAccepted|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest>', Pipeline::choose($guarded, $parsed));

assertType('Turnout\Pipeline\Pipeline<iterable<Turnout\Pipeline\Tests\Fixtures\Types\Request>, list<Turnout\Pipeline\Tests\Fixtures\Types\User>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest>', Pipeline::each($parsed));

// what makes a pipeline (a class whose __invoke() returns it) is typed as the pipeline it makes
final class MakeParsed
{
    /** @return Pipeline<Request, User, InvalidRequest|\Turnout\Pipeline\BrokenPipe> */
    public function __invoke(): Pipeline
    {
        return Pipeline::for(Request::class)->pipe(new Parse());
    }
}
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\User, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\NoneAccepted|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest>', Pipeline::choose($guarded, new MakeParsed()));
assertType('Turnout\Pipeline\Pipeline<iterable<Turnout\Pipeline\Tests\Fixtures\Types\Request>, list<Turnout\Pipeline\Tests\Fixtures\Types\User>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest>', Pipeline::each(new MakeParsed()));
assertType('Turnout\Pipeline\Pipeline<iterable<Turnout\Pipeline\Tests\Fixtures\Types\Request>, list<Turnout\Pipeline\Tests\Fixtures\Types\User>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Invalid<Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest>>', Pipeline::validateEach(new MakeParsed()));

$orders = Pipeline::for(Request::class)->pipe(static fn (Request $r): Orders|Down => $r->path === '' ? new Down() : new Orders());
final class CountOrTaken
{
    /** @param array{user: User, orders: Orders} $parts */
    public function __invoke(array $parts): int|Taken { return random_int(0, 1) === 0 ? new Taken() : random_int(1, 9); }
}
// all: the values by name; the next step uses them
$joined = Pipeline::all(['user' => $parsed, 'orders' => $orders]);
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Request, array{user: Turnout\\Pipeline\\Tests\\Fixtures\\Types\\User, orders: Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Orders}, Turnout\\Pipeline\\BrokenPipe|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Down|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\InvalidRequest>', $joined);
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Request, Turnout\\Pipeline\\Tests\\Fixtures\\Types\\UserWithOrders, Turnout\\Pipeline\\BrokenPipe|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Down|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\InvalidRequest>', $joined->pipe(static fn (array $parts): UserWithOrders => new UserWithOrders(...$parts)));
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Request, int, Turnout\\Pipeline\\BrokenPipe|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Down|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\InvalidRequest|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Taken>', $joined->pipe(new CountOrTaken()));

// tee: the value goes on unchanged; an error the action may return joins the errors
final class Mailed implements DomainError {}
final class Mail { public function __invoke(User $u): Mailed|null { return random_int(0, 1) === 0 ? null : new Mailed(); } }
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\User, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest>', $parsed->tee(static function (User $u): void {}));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\User, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest|Turnout\Pipeline\Tests\Fixtures\Types\Mailed>', $parsed->tee(new Mail()));

// a pipeline as an error handler: it takes the error it starts from, as its input; what it gives
// recovers, its own errors join the rest
final class Log { public function __invoke(Taken $e): void {} }
$answerTaken = Pipeline::for(Taken::class)->tee(new Log())->pipe(static fn (Taken $e): Response => new Response());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Taken, Turnout\Pipeline\Tests\Fixtures\Types\Response, Turnout\Pipeline\BrokenPipe>', $answerTaken);
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Request, Turnout\Pipeline\Tests\Fixtures\Types\Response, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Down|Turnout\Pipeline\Tests\Fixtures\Types\InvalidRequest>', $saved->pipeError($answerTaken));

// a pipeline with every error handled can be used further: no unresolvable type
assertType('Turnout\Pipeline\Pipeline<iterable<Turnout\Pipeline\Tests\Fixtures\Types\Request>, list<Turnout\Pipeline\Tests\Fixtures\Types\Response>, *NEVER*>', Pipeline::each($all));
