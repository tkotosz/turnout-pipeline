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

$both = Construct::all(Pipeline::for(Request::class)->pipe(new LoadUser()), Pipeline::for(Request::class)->pipe(new LoadOrders()));

$both->into(static fn (User $u, Orders $o): UserWithOrders => new UserWithOrders($u, $o));   // fine
$both->into(static fn (Orders $o, User $u): UserWithOrders => new UserWithOrders($u, $o));   // swapped
$both->into(static fn (User $u): User => $u);                                                // one parameter short

$checks = Construct::validateAll(Pipeline::for(Request::class)->pipe(new LoadUser()), Pipeline::for(Request::class)->pipe(new LoadOrders()));
$checks->into(static fn (Orders $o, User $u): UserWithOrders => new UserWithOrders($u, $o));   // swapped
