<?php

declare(strict_types=1);

namespace Pipeline\Tests\Fixtures\Types;

use Pipeline\Construct;
use Pipeline\DomainError;
use Pipeline\NotAccepted;
use Pipeline\Pipeline;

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
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\Types\Request, Pipeline\Tests\Fixtures\Types\Request, never>', $start);

$parsed = $start->pipe(new Parse());
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\Types\Request, Pipeline\Tests\Fixtures\Types\User, Pipeline\BrokenPipe|Pipeline\Tests\Fixtures\Types\InvalidRequest>', $parsed);

$saved = $parsed->pipe(new Save())->pipe(new Respond());
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\Types\Request, Pipeline\Tests\Fixtures\Types\Response, Pipeline\BrokenPipe|Pipeline\Tests\Fixtures\Types\Down|Pipeline\Tests\Fixtures\Types\InvalidRequest|Pipeline\Tests\Fixtures\Types\Taken>', $saved);

$handled = $saved
    ->pipeError(static fn (Taken $e): Response => new Response())
    ->pipeError(static fn (InvalidRequest|Down $e): Response|Taken => $e instanceof Down ? new Taken() : new Response());
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\Types\Request, Pipeline\Tests\Fixtures\Types\Response, Pipeline\BrokenPipe|Pipeline\Tests\Fixtures\Types\Taken>', $handled);

$all = $handled->pipeError(static fn (Taken|\Pipeline\BrokenPipe $e): Response => new Response());
// no error left: an empty union, which PHPStan prints *NEVER* (accepted wherever `never` is required)
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\Types\Request, Pipeline\Tests\Fixtures\Types\Response, *NEVER*>', $all);
assertType('Pipeline\Tests\Fixtures\Types\Response', $all(new Request()));

$guarded = Pipeline::for(Request::class)
    ->pipe(static fn (Request $r): Request|NotAccepted => $r->path === '' ? new NotAccepted() : $r)
    ->pipe(new Parse());
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\Types\Request, Pipeline\Tests\Fixtures\Types\User, Pipeline\BrokenPipe|Pipeline\NoneAccepted|Pipeline\Tests\Fixtures\Types\InvalidRequest>', Construct::choose($guarded, $parsed));

assertType('Pipeline\Pipeline<list<Pipeline\Tests\Fixtures\Types\Request>, list<Pipeline\Tests\Fixtures\Types\User>, Pipeline\BrokenPipe|Pipeline\Tests\Fixtures\Types\InvalidRequest>', Construct::each($parsed));

$orders = Pipeline::for(Request::class)->pipe(static fn (Request $r): Orders|Down => $r->path === '' ? new Down() : new Orders());
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\Types\Request, Pipeline\Tests\Fixtures\Types\UserWithOrders, Pipeline\BrokenPipe|Pipeline\Tests\Fixtures\Types\Down|Pipeline\Tests\Fixtures\Types\InvalidRequest>', Construct::all(UserWithOrders::class, user: $parsed, orders: $orders));
