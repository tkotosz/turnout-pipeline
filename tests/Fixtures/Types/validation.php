<?php

declare(strict_types=1);

namespace Pipeline\Tests\Fixtures\Types\Validation;

use Pipeline\BrokenPipe;
use Pipeline\Construct;
use Pipeline\DomainError;
use Pipeline\Invalid;
use Pipeline\Pipeline;

use function PHPStan\Testing\assertType;

final class Form { public string $name = ''; public string $email = ''; }
final class Name {}
final class Email {}
final class Applicant { public function __construct(public Name $name, public Email $email) {} }
final class NameTooShort implements DomainError {}
final class EmailInvalid implements DomainError {}
final class CheckName { public function __invoke(Form $f): Name|NameTooShort { return $f->name === '' ? new NameTooShort() : new Name(); } }
final class CheckEmail { public function __invoke(Form $f): Email|EmailInvalid { return $f->email === '' ? new EmailInvalid() : new Email(); } }
final class Response {}

$name = Pipeline::for(Form::class)->pipe(new CheckName());
$email = Pipeline::for(Form::class)->pipe(new CheckEmail());

$signUp = Construct::validateAll(['name' => $name, 'email' => $email]);
assertType('Pipeline\\Pipeline<Pipeline\\Tests\\Fixtures\\Types\\Validation\\Form, array{name: Pipeline\\Tests\\Fixtures\\Types\\Validation\\Name, email: Pipeline\\Tests\\Fixtures\\Types\\Validation\\Email}, Pipeline\\BrokenPipe|Pipeline\\Invalid<Pipeline\\Tests\\Fixtures\\Types\\Validation\\EmailInvalid|Pipeline\\Tests\\Fixtures\\Types\\Validation\\NameTooShort>>', $signUp);
// the next step makes what it likes of the fields: here, spread into a constructor by name
$applicant = $signUp->pipe(static fn (array $fields): Applicant => new Applicant(...$fields));
assertType('Pipeline\\Pipeline<Pipeline\\Tests\\Fixtures\\Types\\Validation\\Form, Pipeline\\Tests\\Fixtures\\Types\\Validation\\Applicant, Pipeline\\BrokenPipe|Pipeline\\Invalid<Pipeline\\Tests\\Fixtures\\Types\\Validation\\EmailInvalid|Pipeline\\Tests\\Fixtures\\Types\\Validation\\NameTooShort>>', $applicant);

$answered = $applicant
    ->pipe(static fn (Applicant $a): Response => new Response())
    ->pipeError(static fn (Invalid $invalid): Response => new Response());
assertType('Pipeline\Pipeline<Pipeline\Tests\Fixtures\Types\Validation\Form, Pipeline\Tests\Fixtures\Types\Validation\Response, Pipeline\BrokenPipe>', $answered);

$rows = Construct::validateEach($name);
assertType('Pipeline\Pipeline<list<Pipeline\Tests\Fixtures\Types\Validation\Form>, list<Pipeline\Tests\Fixtures\Types\Validation\Name>, Pipeline\BrokenPipe|Pipeline\Invalid<Pipeline\Tests\Fixtures\Types\Validation\NameTooShort>>', $rows);

/** @param Invalid<NameTooShort|EmailInvalid> $invalid */
function messages(Invalid $invalid): void
{
    assertType('non-empty-array<Pipeline\Tests\Fixtures\Types\Validation\EmailInvalid|Pipeline\Tests\Fixtures\Types\Validation\NameTooShort>', $invalid->errors);
}
