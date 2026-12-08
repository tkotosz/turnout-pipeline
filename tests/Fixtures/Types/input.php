<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Types\Input;

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;
use Tkotosz\Types\Type;

use function PHPStan\Testing\assertType;

final class User {}
interface Named {}
interface Dated {}
final class Response {}
final class Taken implements DomainError {}
final class Down implements DomainError {}
final class InvalidEmail implements DomainError {}
final class CheckEmail { public function __invoke(string $email): string|InvalidEmail { return str_contains($email, '@') ? $email : new InvalidEmail(); } }

// what a pipeline takes: a class string, or a Type
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Input\User, Turnout\Pipeline\Tests\Fixtures\Types\Input\User, never>', Pipeline::for(User::class));
assertType('Turnout\Pipeline\Pipeline<string, string, never>', Pipeline::for(Type::string(), 'Check an email'));
assertType('Turnout\Pipeline\Pipeline<list<Turnout\Pipeline\Tests\Fixtures\Types\Input\User>, list<Turnout\Pipeline\Tests\Fixtures\Types\Input\User>, never>', Pipeline::for(Type::listOf(User::class)));
assertType('Turnout\Pipeline\Pipeline<list<string>, list<string>, never>', Pipeline::for(Type::listOf(Type::string())));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Input\Down|Turnout\Pipeline\Tests\Fixtures\Types\Input\Taken, Turnout\Pipeline\Tests\Fixtures\Types\Input\Down|Turnout\Pipeline\Tests\Fixtures\Types\Input\Taken, never>', Pipeline::for(Type::anyOf(Taken::class, Down::class)));
assertType('Turnout\Pipeline\Pipeline<int|string, int|string, never>', Pipeline::for(Type::anyOf(Type::int(), Type::string())));
assertType('Turnout\Pipeline\Pipeline<list<Turnout\Pipeline\Tests\Fixtures\Types\Input\User>|Turnout\Pipeline\Tests\Fixtures\Types\Input\User, list<Turnout\Pipeline\Tests\Fixtures\Types\Input\User>|Turnout\Pipeline\Tests\Fixtures\Types\Input\User, never>', Pipeline::for(Type::anyOf(User::class, Type::listOf(User::class))));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Input\Dated&Turnout\Pipeline\Tests\Fixtures\Types\Input\Named, Turnout\Pipeline\Tests\Fixtures\Types\Input\Dated&Turnout\Pipeline\Tests\Fixtures\Types\Input\Named, never>', Pipeline::for(Type::allOf(Named::class, Dated::class)));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Input\User|null, Turnout\Pipeline\Tests\Fixtures\Types\Input\User|null, never>', Pipeline::for(Type::nullable(User::class)));

// the next step's closure parameters are typed from it: no @param needed
Pipeline::for(Type::listOf(User::class))->pipe(static function (array $users): int {
    assertType('list<Turnout\Pipeline\Tests\Fixtures\Types\Input\User>', $users);

    return count($users);
});
Pipeline::for(Type::anyOf(Taken::class, Down::class))->pipe(static function ($e): Response {
    assertType('Turnout\Pipeline\Tests\Fixtures\Types\Input\Down|Turnout\Pipeline\Tests\Fixtures\Types\Input\Taken', $e);

    return new Response();
});
assertType('Turnout\Pipeline\Pipeline<list<Turnout\Pipeline\Tests\Fixtures\Types\Input\User>, int<0, max>, Turnout\Pipeline\BrokenPipe>', Pipeline::for(Type::listOf(User::class))->pipe(static fn (array $users): int => count($users)));

// each and validateEach over strings
$check = Pipeline::for(Type::string())->pipe(new CheckEmail());
assertType('Turnout\Pipeline\Pipeline<iterable<string>, list<string>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Input\InvalidEmail>', Pipeline::each($check));
assertType('Turnout\Pipeline\Pipeline<iterable<string>, list<string>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Invalid<Turnout\Pipeline\Tests\Fixtures\Types\Input\InvalidEmail>>', Pipeline::validateEach($check));

// a handler pipeline from a union of errors
$answer = Pipeline::for(Type::anyOf(Taken::class, Down::class), 'Answer')->pipe(static fn (Taken|Down $e): Response => new Response());
$app = Pipeline::for(User::class)
    ->pipe(static fn (User $u): Response|Taken|Down => match (random_int(0, 2)) { 0 => new Taken(), 1 => new Down(), default => new Response() })
    ->pipeError($answer);
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Input\User, Turnout\Pipeline\Tests\Fixtures\Types\Input\Response, Turnout\Pipeline\BrokenPipe>', $app);
