<?php

declare(strict_types=1);

namespace Turnout\Tests\Fixtures\Types\Named;

use Turnout\Construct;
use Turnout\DomainError;
use Turnout\NoThrow;
use Turnout\Pipeline;

use function PHPStan\Testing\assertType;

final class Email { #[NoThrow] public function __construct(public string $value) {} }
final class InvalidEmail implements DomainError {}
final class User {}
final class Request { public function __construct(public string $email = '') {} }
final class Taken implements DomainError {}

final class CheckEmail
{
    public function __invoke(string $email): Email|InvalidEmail
    {
        return str_contains($email, '@') ? new Email($email) : new InvalidEmail();
    }
}

final class QuietCheck
{
    #[NoThrow]
    public function __invoke(string $email): Email|InvalidEmail
    {
        return str_contains($email, '@') ? new Email($email) : new InvalidEmail();
    }
}

final class CountUsers
{
    /** @param list<User> $users */
    public function __invoke(array $users): int
    {
        return count($users);
    }
}

/** @param list<User> $users */
function countUsers(array $users): int
{
    return count($users);
}

// 1. a closure on a scalar
assertType('Turnout\Pipeline<string, Turnout\Tests\Fixtures\Types\Named\Email, Turnout\BrokenPipe|Turnout\Tests\Fixtures\Types\Named\InvalidEmail>', Pipeline::named('Check an email')->pipe(static fn (string $email): Email|InvalidEmail => str_contains($email, '@') ? new Email($email) : new InvalidEmail()));
assertType('Turnout\Pipeline<int, int, Turnout\BrokenPipe>', Pipeline::named('Double')->pipe(static fn (int $n): int => $n * 2));

// 2. an invokable class
assertType('Turnout\Pipeline<string, Turnout\Tests\Fixtures\Types\Named\Email, Turnout\BrokenPipe|Turnout\Tests\Fixtures\Types\Named\InvalidEmail>', Pipeline::named('Check an email')->pipe(new CheckEmail()));

// 3. a list, from PHPDoc on a class (an arrow function's @param is not read) and on a closure
assertType('Turnout\Pipeline<list<Turnout\Tests\Fixtures\Types\Named\User>, int, Turnout\BrokenPipe>', Pipeline::named('Count')->pipe(new CountUsers()));
// a closure kept in a variable: the @param before the assignment is not the closure's
/** @param list<User> $users */
$count = static function (array $users): int { return count($users); };
assertType('Turnout\Pipeline<array, int<0, max>, Turnout\BrokenPipe>', Pipeline::named('Count')->pipe($count));
// written in the call: not read either (the parser gives the doc comment to the argument)
assertType('Turnout\Pipeline<array, int<0, max>, Turnout\BrokenPipe>', Pipeline::named('Count')->pipe(/** @param list<User> $users */ static function (array $users): int { return count($users); }));
// the doc comment on the closure itself, after the =: not read either
$counted = /** @param list<User> $users */ static function (array $users): int { return count($users); };
assertType('Turnout\Pipeline<array, int<0, max>, Turnout\BrokenPipe>', Pipeline::named('Count')->pipe($counted));
// a function, as a first-class callable
assertType('Turnout\Pipeline<list<Turnout\Tests\Fixtures\Types\Named\User>, int, Turnout\BrokenPipe>', Pipeline::named('Count')->pipe(countUsers(...)));

// 4. a first step that throws nothing adds no BrokenPipe
assertType('Turnout\Pipeline<string, Turnout\Tests\Fixtures\Types\Named\Email, Turnout\Tests\Fixtures\Types\Named\InvalidEmail>', Pipeline::named('Check an email')->pipe(new QuietCheck()));
assertType('Turnout\Pipeline<int, int, *NEVER*>', Pipeline::named('Double')->pipe(/** @throws void */ static fn (int $n): int => $n * 2));

// 5. the chain goes on as any pipeline
$checked = Pipeline::named('Check an email')->pipe(new CheckEmail())->pipe(static fn (Email $e): string => $e->value)->pipeError(#[NoThrow] static fn (InvalidEmail $e): string => 'invalid');
assertType('Turnout\Pipeline<string, string, Turnout\BrokenPipe>', $checked);

// 6. inside each() and validateEach(): a list of scalars
assertType('Turnout\Pipeline<list<string>, list<Turnout\Tests\Fixtures\Types\Named\Email>, Turnout\BrokenPipe|Turnout\Tests\Fixtures\Types\Named\InvalidEmail>', Construct::each(Pipeline::named('Check an email')->pipe(new CheckEmail())));
assertType('Turnout\Pipeline<list<string>, list<Turnout\Tests\Fixtures\Types\Named\Email>, Turnout\BrokenPipe|Turnout\Invalid<Turnout\Tests\Fixtures\Types\Named\InvalidEmail>>', Construct::validateEach(Pipeline::named('Check an email')->pipe(new CheckEmail())));

// 7. a pipeline or a construct as the first step: the input is theirs
$inner = Pipeline::for(Request::class)->pipe(static fn (Request $r): string => $r->email);
assertType('Turnout\Pipeline<Turnout\Tests\Fixtures\Types\Named\Request, string, Turnout\BrokenPipe>', Pipeline::named('Outer')->pipe($inner));
$signUp = Construct::validateAll([
    'email' => Pipeline::for(Request::class)->pipe(static fn (Request $r): Email|InvalidEmail => str_contains($r->email, '@') ? new Email($r->email) : new InvalidEmail()),
]);
assertType('Turnout\Pipeline<Turnout\Tests\Fixtures\Types\Named\Request, array{email: Turnout\Tests\Fixtures\Types\Named\Email}, Turnout\BrokenPipe|Turnout\Invalid<Turnout\Tests\Fixtures\Types\Named\InvalidEmail>>', Pipeline::named('Sign up')->pipe($signUp));

// 8. tee first: an error-handling pipeline starting from the error it takes
assertType('Turnout\Pipeline<Turnout\Tests\Fixtures\Types\Named\Taken, Turnout\Tests\Fixtures\Types\Named\Taken, Turnout\BrokenPipe>', Pipeline::named('Answer a conflict')->tee(static function (Taken $e): void {}));

// 9. a step without a parameter type: mixed in
assertType('Turnout\Pipeline<mixed, int, Turnout\BrokenPipe>', Pipeline::named('Untyped')->pipe(static fn ($x): int => 1));
