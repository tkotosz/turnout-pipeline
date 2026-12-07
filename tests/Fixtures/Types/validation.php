<?php

declare(strict_types=1);

namespace Turnout\Tests\Fixtures\Types\Validation;

use Turnout\BrokenPipe;
use Turnout\Construct;
use Turnout\DomainError;
use Turnout\Invalid;
use Turnout\Pipeline;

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
assertType('Turnout\\Pipeline<Turnout\\Tests\\Fixtures\\Types\\Validation\\Form, array{name: Turnout\\Tests\\Fixtures\\Types\\Validation\\Name, email: Turnout\\Tests\\Fixtures\\Types\\Validation\\Email}, Turnout\\BrokenPipe|Turnout\\Invalid<Turnout\\Tests\\Fixtures\\Types\\Validation\\EmailInvalid|Turnout\\Tests\\Fixtures\\Types\\Validation\\NameTooShort>>', $signUp);
// the next step makes what it likes of the fields: here, spread into a constructor by name
$applicant = $signUp->pipe(static fn (array $fields): Applicant => new Applicant(...$fields));
assertType('Turnout\\Pipeline<Turnout\\Tests\\Fixtures\\Types\\Validation\\Form, Turnout\\Tests\\Fixtures\\Types\\Validation\\Applicant, Turnout\\BrokenPipe|Turnout\\Invalid<Turnout\\Tests\\Fixtures\\Types\\Validation\\EmailInvalid|Turnout\\Tests\\Fixtures\\Types\\Validation\\NameTooShort>>', $applicant);

$answered = $applicant
    ->pipe(static fn (Applicant $a): Response => new Response())
    ->pipeError(static fn (Invalid $invalid): Response => new Response());
assertType('Turnout\Pipeline<Turnout\Tests\Fixtures\Types\Validation\Form, Turnout\Tests\Fixtures\Types\Validation\Response, Turnout\BrokenPipe>', $answered);

$rows = Construct::validateEach($name);
assertType('Turnout\Pipeline<iterable<Turnout\Tests\Fixtures\Types\Validation\Form>, list<Turnout\Tests\Fixtures\Types\Validation\Name>, Turnout\BrokenPipe|Turnout\Invalid<Turnout\Tests\Fixtures\Types\Validation\NameTooShort>>', $rows);

/** @param Invalid<NameTooShort|EmailInvalid> $invalid */
function messages(Invalid $invalid): void
{
    assertType('non-empty-array<Turnout\Tests\Fixtures\Types\Validation\EmailInvalid|Turnout\Tests\Fixtures\Types\Validation\NameTooShort>', $invalid->errors);
}
