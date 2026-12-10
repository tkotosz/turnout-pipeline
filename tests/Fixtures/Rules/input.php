<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Rules\Input;

use Tkotosz\Types\Type;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Pipeline;

final class Response {}
final class Taken implements DomainError {}
final class Down implements DomainError {}

// a step taking something else
Pipeline::for(Type::string())->pipe(static fn (int $n): int => $n);

// a step taking only part of the union
Pipeline::for(Type::anyOf(Taken::class, Down::class))->pipe(static fn (Taken $e): Response => new Response());

// a class that does not exist
Pipeline::for(Type::listOf(Usr::class));

// a string that is not a class: a type is written with Type
Pipeline::for('list<Response>');
