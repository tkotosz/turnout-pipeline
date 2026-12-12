<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Types\AllInput;

use Turnout\Pipeline\Pipeline;

use function PHPStan\Testing\assertType;

interface HasId {}
final class Request implements HasId { public string $path = '/'; }
final class Job implements HasId {}
final class User {}
final class Orders {}
final class FindUser { public function __invoke(Request $r): User { return new User(); } }
final class FindOrders { public function __invoke(HasId $h): Orders { return new Orders(); } }

// every part gets the same input: the all takes what every one of them takes (Request&HasId is
// Request), not what any of them takes (HasId would let a Job through to FindUser)
$user = Pipeline::for(Request::class)->pipe(new FindUser());
$orders = Pipeline::for(HasId::class)->pipe(new FindOrders());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Request, array{user: Turnout\Pipeline\Tests\Fixtures\Types\AllInput\User, orders: Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Orders}, Turnout\Pipeline\BrokenPipe>', Pipeline::all(['user' => $user, 'orders' => $orders]));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Request, array{orders: Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Orders, user: Turnout\Pipeline\Tests\Fixtures\Types\AllInput\User}, Turnout\Pipeline\BrokenPipe>', Pipeline::validateAll(['orders' => $orders, 'user' => $user]));
// a part alone: its own input
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\AllInput\HasId, array{orders: Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Orders}, Turnout\Pipeline\BrokenPipe>', Pipeline::all(['orders' => $orders]));
// made into an object of the class named: its type, the errors and BrokenPipe (the constructor may throw)
final class UserWithOrders { public function __construct(public User $user, public Orders $orders) {} }
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Request, Turnout\Pipeline\Tests\Fixtures\Types\AllInput\UserWithOrders, Turnout\Pipeline\BrokenPipe>', Pipeline::all(['user' => $user, 'orders' => $orders], into: UserWithOrders::class));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Request, Turnout\Pipeline\Tests\Fixtures\Types\AllInput\UserWithOrders, Turnout\Pipeline\BrokenPipe>', Pipeline::validateAll(['user' => $user, 'orders' => $orders], into: UserWithOrders::class));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Request, array{user: Turnout\Pipeline\Tests\Fixtures\Types\AllInput\User, orders: Turnout\Pipeline\Tests\Fixtures\Types\AllInput\Orders}, Turnout\Pipeline\BrokenPipe>', Pipeline::all(['user' => $user, 'orders' => $orders], into: null));
