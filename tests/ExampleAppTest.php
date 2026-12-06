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
    /** @return iterable<string, array{Request, int, string}> */
    public static function requests(): iterable
    {
        yield 'a user created' => [new Request('POST', '/users', ['name' => 'grace', 'email' => 'grace@example.com']), 201, 'created grace'];
        yield 'an email already taken' => [new Request('POST', '/users', ['name' => 'ada2', 'email' => 'ada@example.com']), 409, 'ada@example.com is taken'];
        yield 'every invalid field at once' => [new Request('POST', '/users', ['name' => 'x', 'email' => 'nope']), 422, 'name: at least 2 characters; email: an email address, with an @'];
        yield 'one invalid field' => [new Request('POST', '/users', ['name' => 'grace', 'email' => 'nope']), 422, 'email: an email address, with an @'];
        yield 'a user found' => [new Request('GET', '/users/ada'), 200, 'ada <ada@example.com>'];
        yield 'every user listed' => [new Request('GET', '/users'), 200, 'ada <ada@example.com>'];
        yield 'no such user' => [new Request('GET', '/users/bob'), 404, 'no user bob'];
        yield 'no such page' => [new Request('GET', '/nowhere'), 404, 'no such page'];
    }

    #[DataProvider('requests')]
    public function testEachRequestIsAnswered(Request $request, int $status, string $body): void
    {
        $app = App::pipeline(new Users(['ada' => new User('ada', 'ada@example.com')]));

        $response = $app($request);

        self::assertSame([$status, $body], [$response->status, $response->body]);
    }

    public function testAConflictIsAnsweredWhenTheLogIsDown(): void
    {
        $app = App::pipeline(new Users(['ada' => new User('ada', 'ada@example.com')]), new Log(working: false));

        $response = $app(new Request('POST', '/users', ['name' => 'ada2', 'email' => 'ada@example.com']));

        self::assertSame([409, 'ada@example.com is taken'], [$response->status, $response->body]);
    }

    public function testAConflictIsLogged(): void
    {
        $log = new Log();
        $app = App::pipeline(new Users(['ada' => new User('ada', 'ada@example.com')]), $log);

        $app(new Request('POST', '/users', ['name' => 'ada2', 'email' => 'ada@example.com']));

        self::assertSame(['sign-up with ada@example.com, already taken'], $log->lines);
    }
}
