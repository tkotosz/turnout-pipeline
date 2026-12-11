<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Fixtures\Types\Effects;

use Turnout\Pipeline\Answer;
use Turnout\Pipeline\Ask;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Effect;
use Turnout\Pipeline\Effects;
use Turnout\Pipeline\Pipeline;
use Turnout\Pipeline\Progress;
use Turnout\Pipeline\Stop;
use Turnout\Pipeline\Waiting;

use function PHPStan\Testing\assertType;

final class Matches {}
final class Deleted {}
final class NotConfirmed implements DomainError {}

/** @implements Effect<bool> */
final class Confirm implements Effect {}

/** @implements Effect<string> */
final class AskName implements Effect {}

final class Delete
{
    /** @return \Generator<int, Confirm|AskName|Progress|Waiting, mixed, Deleted|NotConfirmed> */
    #[Effects]
    public function __invoke(Matches $matches): \Generator
    {
        // each question's answer by its own type, null when not answered
        $sure = yield from Ask::for(new Confirm());
        assertType('bool|null', $sure);
        $name = yield from Ask::for(new AskName());
        assertType('string|null', $name);
        yield new Progress(1, 1);
        // a report's answer: Stop to end the step, null to go on
        $stop = yield from Ask::for(new Progress(2, 2));
        assertType('Turnout\\Pipeline\\Stop|null', $stop);
        assertType('Turnout\\Pipeline\\Stop|null', yield from Ask::for(new Waiting()));

        return $sure === true ? new Deleted() : new NotConfirmed();
    }
}

// a step marked #[Effects] gives what its generator returns: given as an object, by class, as a closure
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, Turnout\Pipeline\Tests\Fixtures\Types\Effects\Deleted, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Effects\NotConfirmed>', Pipeline::for(Matches::class)->pipe(new Delete()));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, Turnout\Pipeline\Tests\Fixtures\Types\Effects\Deleted, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Effects\NotConfirmed>', Pipeline::for(Matches::class)->pipe(Delete::class));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, 1, Turnout\Pipeline\BrokenPipe>', Pipeline::for(Matches::class)->pipe(
    /** @return \Generator<int, Progress, mixed, int> */
    #[Effects] static function (Matches $m): \Generator {
        yield new Progress(1);

        return 1;
    },
));

// a handler: its error taken, what it returns on the value track
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, \'no\'|\'yes\'|Turnout\Pipeline\Tests\Fixtures\Types\Effects\Deleted, Turnout\Pipeline\BrokenPipe>', Pipeline::for(Matches::class)->pipe(new Delete())->pipeError(
    /** @return \Generator<int, Confirm, mixed, string> */
    #[Effects] static function (NotConfirmed $e): \Generator {
        $again = yield from Ask::for(new Confirm());

        return $again === true ? 'yes' : 'no';
    },
));

// an action: the value goes on, its errors join the error track
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Effects\NotConfirmed>', Pipeline::for(Matches::class)->tee(new Delete()));

// a generator not marked is a value (a lazy list)
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, Generator<int, 1, mixed, void>, Turnout\Pipeline\BrokenPipe>', Pipeline::for(Matches::class)->pipe(
    /** @return \Generator<int, int, mixed, void> */
    static function (Matches $m): \Generator {
        yield 1;
    },
));

// answers typed by the effect
assertType('Turnout\Pipeline\Answer<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Confirm>', Answer::to(Confirm::class, static fn (Confirm $q): bool => true));
assertType('Turnout\\Pipeline\\Answer<Turnout\\Pipeline\\Progress>', Answer::to(Progress::class, static fn (Progress $p): Stop => new Stop()));

// answering: what its pipeline gives, and a BrokenPipe when what makes the answers may throw
/** @return list<Answer<*>> */
function answers(Matches $m): array
{
    return [Answer::to(Confirm::class, static fn (Confirm $q): bool => true)];
}
$deleting = Pipeline::for(Matches::class)->pipe(new Delete());
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, Turnout\Pipeline\Tests\Fixtures\Types\Effects\Deleted, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Effects\NotConfirmed>', Pipeline::answering(answers(...), $deleting));
assertType('Turnout\Pipeline\Pipeline<Turnout\Pipeline\Tests\Fixtures\Types\Effects\Matches, Turnout\Pipeline\Tests\Fixtures\Types\Effects\Deleted, Turnout\Pipeline\BrokenPipe|Turnout\Pipeline\Tests\Fixtures\Types\Effects\NotConfirmed>', Pipeline::for(Matches::class)->pipe(Pipeline::answering(answers(...), $deleting)));
