<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Types\Validation;

use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Invalid;
use Turnout\Pipeline\Pipeline;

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

$signUp = Pipeline::validateAll(['name' => $name, 'email' => $email]);
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\Form, array{name: Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\Name, email: Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\Email}, Turnout\\Pipeline\\BrokenPipe|Turnout\\Pipeline\\Invalid<Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\EmailInvalid|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\NameTooShort>>', $signUp);
// the next step makes what it likes of the fields: here, spread into a constructor by name
$applicant = $signUp->pipe(static fn (array $fields): Applicant => new Applicant(...$fields));
assertType('Turnout\\Pipeline\\Pipeline<Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\Form, Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\Applicant, Turnout\\Pipeline\\BrokenPipe|Turnout\\Pipeline\\Invalid<Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\EmailInvalid|Turnout\\Pipeline\\Tests\\Fixtures\\Types\\Validation\\NameTooShort>>', $applicant);

$answered = $applicant
    ->pipe(static fn (Applicant $a): Response => new Response())
    ->pipeError(static fn (Invalid $invalid): Response => new Response());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Validation\Form, Turnout\Pipeline\Tests\Fixtures\Types\Validation\Response, Turnout\Pipeline\BrokenPipe>', $answered);

$rows = Pipeline::validateEach($name);
assertType('Turnout\Pipeline\Pipeline<iterable<Turnout\Pipeline\Tests\Fixtures\Types\Validation\Form>, list<Turnout\Pipeline\Tests\Fixtures\Types\Validation\Name>, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Invalid<Turnout\Pipeline\Tests\Fixtures\Types\Validation\NameTooShort>>', $rows);

/** @param Invalid<NameTooShort|EmailInvalid> $invalid */
function messages(Invalid $invalid): void
{
    assertType('non-empty-array<Turnout\Pipeline\Tests\Fixtures\Types\Validation\EmailInvalid|Turnout\Pipeline\Tests\Fixtures\Types\Validation\NameTooShort>', $invalid->errors);
}
