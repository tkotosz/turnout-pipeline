<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Types\EachIterable;

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;
use Tkotosz\Types\Type;

use function PHPStan\Testing\assertType;

final class User {}
final class Missing implements DomainError {}
final class Name { public function __invoke(User $u): string|Missing { return random_int(0, 1) === 1 ? 'ada' : new Missing(); } }

/** @implements \IteratorAggregate<int, User> */
final class Users implements \IteratorAggregate
{
    /** @return \ArrayIterator<int, User> */
    public function getIterator(): \ArrayIterator { return new \ArrayIterator([]); }
}

/** @return \Generator<int, User> */
function users(): \Generator { yield new User(); }

$names = Pipeline::each(Pipeline::for(User::class)->pipe(new Name()));
assertType('Turnout\Pipeline\Pipeline<iterable<Turnout\Pipeline\Tests\Fixtures\Types\EachIterable\User>, list<string>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\EachIterable\Missing>', $names);
assertType('Turnout\Pipeline\Pipeline<iterable<Turnout\Pipeline\Tests\Fixtures\Types\EachIterable\User>, list<string>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Invalid<Turnout\Pipeline\Tests\Fixtures\Types\EachIterable\Missing>>', Pipeline::validateEach(Pipeline::for(User::class)->pipe(new Name())));

// what goes in: a list, a collection, a generator, an array keyed by name; a list comes out
assertType('list<string>|Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\EachIterable\Missing', $names([new User()]));
$names(new Users());
$names(users());
$names(['ada' => new User()]);

// as a step after one giving a collection
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\EachIterable\Users, list<string>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\EachIterable\Missing>', Pipeline::for(Users::class)->pipe($names));

// over strings
assertType('Turnout\Pipeline\Pipeline<iterable<string>, list<int<0, max>>, Turnout\Pipeline\BrokenPipe>', Pipeline::each(Pipeline::for(Type::string())->pipe(static fn (string $s): int => strlen($s))));
