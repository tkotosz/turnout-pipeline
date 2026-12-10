<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests\Names;

use function Turnout\Pipeline\Tests\Names\Imports as Importing;
use const Turnout\Pipeline\Tests\Names\Imports as IMPORTED;
use Turnout\Pipeline\{BrokenPipe, Invalid as Problems};
use Turnout\Pipeline\Export as Exporting;
use \Turnout\Pipeline\Progress;
use Turnout\Pipeline\Tests\Word;

// a closure's `use`: no import, though its body names classes
$text = 'x';
$closure = static function () use ($text): string {
    return Progress::class . $text;
};

// an import after a block of code
use Turnout\Pipeline\Stop;

/** The imports of this file, read for the types its PHPDoc names. */
final class Imports
{
    private string $text = 'x';

    public function interpolated(): string
    {
        return "{$this->text}";
    }

    use Traits\Word;

    /** @return list<Word> */
    public function __invoke(): array
    {
        return [];
    }
}

/** A function named as the class: imported by `use function`, which is no class import. */
function Imports(): string
{
    return 'a function';
}

/** A constant named as the class: imported by `use const`. */
const Imports = 'a constant';
