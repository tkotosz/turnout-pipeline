<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Types\Interfaces;

use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

use function PHPStan\Testing\assertType;

interface Page {}
final class Request {}
final class Html implements Page {}
final class NoSuchPage implements DomainError {}

final class Render { public function __invoke(Request $r): Page { return new Html(); } }
final class Find { public function __invoke(Request $r): Page|NoSuchPage { return random_int(0, 1) === 0 ? new Html() : new NoSuchPage(); } }

// a step returning an interface gives a value: no Page&DomainError among the errors
$rendered = Pipeline::for(Request::class)->pipe(new Render());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Interfaces\Request, Turnout\Pipeline\Tests\Fixtures\Types\Interfaces\Page, Turnout\Pipeline\BrokenPipe>', $rendered);

// beside a domain error, which is one
$found = Pipeline::for(Request::class)->pipe(new Find());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Interfaces\Request, Turnout\Pipeline\Tests\Fixtures\Types\Interfaces\Page, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Interfaces\NoSuchPage>', $found);

// a handler returning one recovers: the value track gets it, the error track nothing
$answered = $found->pipeError(static fn (NoSuchPage $e): Page => new Html());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Interfaces\Request, Turnout\Pipeline\Tests\Fixtures\Types\Interfaces\Page, Turnout\Pipeline\BrokenPipe>', $answered);
