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

Construct::all(['user' => $user, 'orders' => $orders])->pipe(static fn (array $p): UserWithOrders => new UserWithOrders(...$p));   // fine
Construct::all([$user, $orders]);                                                                                                   // no names
Construct::all(['user' => $user, 'order' => $orders])->pipe(static fn (array $p): UserWithOrders => new UserWithOrders(...$p));    // a name the constructor does not have

// every part gets the same input: a Job is no Request, which the part finding the user takes
interface HasId {}
final class Job implements HasId {}
final class Ask implements HasId {}
final class FindUser { public function __invoke(Ask $a): User { return new User(); } }
final class FindOrders { public function __invoke(HasId $h): Orders { return new Orders(); } }
Construct::all(['user' => Pipeline::for(Ask::class)->pipe(new FindUser()), 'orders' => Pipeline::for(HasId::class)->pipe(new FindOrders())])(new Job());
