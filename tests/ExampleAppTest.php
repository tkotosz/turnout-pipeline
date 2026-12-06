<?php

declare(strict_types=1);

namespace Pipeline\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pipeline\Examples\Users\App;
use Pipeline\Examples\Users\Log;
use Pipeline\Examples\Users\Request;
use Pipeline\Examples\Users\User;
use Pipeline\Examples\Users\Users;

/** The example application: every request answered, every error turned into a response. */
final class ExampleAppTest extends TestCase
{
    /** what a valid sign-up sends besides the name and email */
    private const array PASSWORD = ['password' => 'correct horse', 'confirm' => 'correct horse', 'terms' => 'yes'];

    /** @return iterable<string, array{Request, int, string}> */
    public static function requests(): iterable
    {
        yield 'a user created' => [new Request('POST', '/users', ['name' => 'grace', 'email' => 'grace@example.com', ...self::PASSWORD]), 201, 'created grace'];
        yield 'an email already taken' => [new Request('POST', '/users', ['name' => 'ada2', 'email' => 'ada@example.com', ...self::PASSWORD]), 409, 'ada@example.com is taken'];
        yield 'every invalid field at once' => [new Request('POST', '/users', ['name' => 'x', 'email' => 'nope', 'password' => 'short', 'confirm' => 'other']), 422, 'name: at least 2 characters; email: an email address, with an @; password: at least 8 characters; confirm: the same password, typed again; terms: accepted'];
        yield 'one invalid field' => [new Request('POST', '/users', ['name' => 'grace', 'email' => 'nope', ...self::PASSWORD]), 422, 'email: an email address, with an @'];
        yield 'a user found' => [new Request('GET', '/users/ada'), 200, 'ada <ada@example.com>'];
        yield 'every user listed' => [new Request('GET', '/users'), 200, "ada <ada@example.com>\nalan <alan@example.org>"];
        yield 'no such user' => [new Request('GET', '/users/bob'), 404, 'no user bob'];
        yield 'users imported' => [new Request('POST', '/users/import', rows: [['name' => 'grace', 'email' => 'grace@example.com'], ['name' => 'linus', 'email' => 'linus@example.com']]), 201, 'imported 2 users'];
        yield 'every invalid row at once' => [new Request('POST', '/users/import', rows: [['name' => 'x', 'email' => 'x@example.com'], ['name' => 'grace', 'email' => 'grace@example.com'], ['name' => 'linus', 'email' => 'nope']]), 422, 'row 1: name: at least 2 characters; row 3: email: an email address, with an @'];
        yield 'an import stopped by an email taken' => [new Request('POST', '/users/import', rows: [['name' => 'ada2', 'email' => 'ada@example.com']]), 409, 'ada@example.com is taken'];
        yield 'two users compared' => [new Request('GET', '/compare/ada/alan'), 200, 'ada and alan: different email domains'];
        yield 'a comparison with no such second user' => [new Request('GET', '/compare/ada/bob'), 404, 'no user bob'];
        yield 'a comparison stopped by the first user missing' => [new Request('GET', '/compare/bob/carl'), 404, 'no user bob'];
        yield 'no such page' => [new Request('GET', '/nowhere'), 404, 'no such page'];
    }

    #[DataProvider('requests')]
    public function testEachRequestIsAnswered(Request $request, int $status, string $body): void
    {
        $app = App::pipeline(new Users(['ada' => new User('ada', 'ada@example.com'), 'alan' => new User('alan', 'alan@example.org')]));

        $response = $app($request);

        self::assertSame([$status, $body], [$response->status, $response->body]);
    }

    public function testAConflictIsAnsweredWhenTheLogIsDown(): void
    {
        $app = App::pipeline(new Users(['ada' => new User('ada', 'ada@example.com')]), new Log(working: false));

        $response = $app(new Request('POST', '/users', ['name' => 'ada2', 'email' => 'ada@example.com', ...self::PASSWORD]));

        self::assertSame([409, 'ada@example.com is taken'], [$response->status, $response->body]);
    }

    public function testAStoreThatIsDownIsAnsweredWithA500(): void
    {
        $app = App::pipeline(new Users(up: false));

        $response = $app(new Request('POST', '/users', ['name' => 'linus', 'email' => 'linus@example.com', ...self::PASSWORD]));

        self::assertSame([500, 'something broke'], [$response->status, $response->body]);
    }

    public function testAPasswordTooShortIsReported(): void
    {
        $app = App::pipeline(new Users());

        $response = $app(new Request('POST', '/users', ['name' => 'grace', 'email' => 'grace@example.com', 'password' => 'short', 'confirm' => 'short', 'terms' => 'yes']));

        self::assertSame([422, 'password: at least 8 characters'], [$response->status, $response->body]);
    }

    public function testAConflictIsLogged(): void
    {
        $log = new Log();
        $app = App::pipeline(new Users(['ada' => new User('ada', 'ada@example.com')]), $log);

        $app(new Request('POST', '/users', ['name' => 'ada2', 'email' => 'ada@example.com', ...self::PASSWORD]));

        self::assertSame(['sign-up with ada@example.com, already taken'], $log->lines);
    }
}
