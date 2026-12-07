<?php

declare(strict_types=1);

namespace Turnout\Tests\Fixtures\Types\EachIterable;

use Turnout\Construct;
use Turnout\DomainError;
use Turnout\Pipeline;
use Turnout\Types\Type;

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

$names = Construct::each(Pipeline::for(User::class)->pipe(new Name()));
assertType('Turnout\Pipeline<iterable<Turnout\Tests\Fixtures\Types\EachIterable\User>, list<string>, Turnout\BrokenPipe|Turnout\Tests\Fixtures\Types\EachIterable\Missing>', $names);
assertType('Turnout\Pipeline<iterable<Turnout\Tests\Fixtures\Types\EachIterable\User>, list<string>, Turnout\BrokenPipe|Turnout\Invalid<Turnout\Tests\Fixtures\Types\EachIterable\Missing>>', Construct::validateEach(Pipeline::for(User::class)->pipe(new Name())));

// what goes in: a list, a collection, a generator, an array keyed by name; a list comes out
assertType('list<string>|Turnout\BrokenPipe|Turnout\Tests\Fixtures\Types\EachIterable\Missing', $names([new User()]));
$names(new Users());
$names(users());
$names(['ada' => new User()]);

// as a step after one giving a collection
assertType('Turnout\Pipeline<Turnout\Tests\Fixtures\Types\EachIterable\Users, list<string>, Turnout\BrokenPipe|Turnout\Tests\Fixtures\Types\EachIterable\Missing>', Pipeline::for(Users::class)->pipe($names));

// over strings
assertType('Turnout\Pipeline<iterable<string>, list<int<0, max>>, Turnout\BrokenPipe>', Construct::each(Pipeline::for(Type::string())->pipe(static fn (string $s): int => strlen($s))));
