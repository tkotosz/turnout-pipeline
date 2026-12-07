<?php

declare(strict_types=1);

namespace Turnout\Tests\Fixtures\Rules\EachIterable;

use Turnout\Construct;
use Turnout\Pipeline;

final class User {}
final class Order {}

/** @implements \IteratorAggregate<int, Order> */
final class Orders implements \IteratorAggregate
{
    /** @return \ArrayIterator<int, Order> */
    public function getIterator(): \ArrayIterator { return new \ArrayIterator([]); }
}

$names = Construct::each(Pipeline::for(User::class)->pipe(static fn (User $u): string => 'ada'));

// a collection of something else, passed in
$names(new Orders());

// and piped in
Pipeline::for(Orders::class)->pipe($names);
