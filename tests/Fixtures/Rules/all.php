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

Construct::all(UserWithOrders::class, user: $user, orders: $orders);   // fine
Construct::all(UserWithOrders::class, user: $orders, orders: $user);   // swapped
Construct::all(UserWithOrders::class, user: $user);                    // one missing
Construct::all(UserWithOrders::class, user: $user, orders: $orders, extra: $user);   // one too many
