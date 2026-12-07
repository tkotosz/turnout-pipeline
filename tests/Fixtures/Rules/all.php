<?php

declare(strict_types=1);

namespace Pipeline\Tests\Fixtures\Rules;

use Pipeline\Construct;
use Pipeline\Pipeline;

final class Request {}
final class User {}
final class Orders {}
final class UserWithOrders { public function __construct(public User $user, public Orders $orders) {} }
final class LoadUser { public function __invoke(Request $r): User { return new User(); } }
final class LoadOrders { public function __invoke(Request $r): Orders { return new Orders(); } }

$user = Pipeline::for(Request::class)->pipe(new LoadUser());
$orders = Pipeline::for(Request::class)->pipe(new LoadOrders());

Construct::all(user: $user, orders: $orders)->pipe(static fn (array $p): UserWithOrders => new UserWithOrders(...$p));   // fine
Construct::all($user, orders: $orders);                                                                                    // a part without a name
Construct::validateAll($user, $orders);                                                                                    // two
Construct::all(user: $user, order: $orders)->pipe(static fn (array $p): UserWithOrders => new UserWithOrders(...$p));    // a name the constructor does not have (PHPStan itself)
