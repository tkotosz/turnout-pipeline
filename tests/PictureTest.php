<?php

declare(strict_types=1);

namespace Pipeline\Tests;

use PHPUnit\Framework\TestCase;
use Pipeline\Examples\Users\App;
use Pipeline\Examples\Users\Users;
use Pipeline\Picture\Mermaid;
use Pipeline\Pipeline;

/** A pipeline's picture: its arrows, read back by the labels of the nodes they join. */
final class PictureTest extends TestCase
{
    public function testTheExampleApplicationIsDrawnWithEveryTrack(): void
    {
        $arrows = self::arrows(Mermaid::of(App::pipeline(new Users())->describe()));

        // the value track
        self::assertContains('▶ Request --> Route', $arrows);
        self::assertContains('CheckName --> into User', $arrows);
        self::assertContains('into User --> SaveUser', $arrows);
        self::assertContains('SaveUser --> Created', $arrows);
        self::assertContains('Created --> ✔ Users', $arrows);
        // the error track, each error to the handler that takes it
        self::assertContains('SaveUser -[UserAlreadyExists]-> UserAlreadyExists → Response', $arrows);
        self::assertContains('validate all -[Invalid]-> ReportInvalid', $arrows);
        self::assertContains('FindUser -[UserNotFound]-> UserNotFound → Response', $arrows);
        self::assertContains('⚡ any step throws -[BrokenPipe]-> BrokenPipe → Response', $arrows);
        // choose: a route that does not take the request passes it on; the last one gives NoneAccepted
        self::assertContains('Route -[not accepted]-> Route', $arrows);
        self::assertContains('Route -[NoneAccepted]-> NoneAccepted → Response', $arrows);
        self::assertNotContains('✖ errors out', array_map(static fn (string $a): string => explode(' ', $a)[array_key_last(explode(' ', $a))], $arrows), 'every error is handled');
    }

    public function testErrorsNoHandlerTakesLeaveThePipeline(): void
    {
        $pipeline = Pipeline::for(Word::class, 'Short word')
            ->pipe(static fn (Word $w): string|Empty_ => $w->value === '' ? new Empty_() : $w->value)
            ->pipeError(static fn (Long $e): string => 'long');

        $arrows = self::arrows(Mermaid::of($pipeline->describe()));

        self::assertContains('Word → Empty_|string -[Empty_]-> ✖ errors out', $arrows, implode(' / ', $arrows));
        self::assertNotContains('Word → Empty_|string -[Empty_]-> Long → string', $arrows, 'the handler takes Long, not Empty_');
    }

    /**
     * The arrows of a picture, as `from --> to` or `from -[label]-> to`, each node by the first line
     * of its label (a closure by its file name).
     *
     * @return list<string>
     */
    private static function arrows(string $mermaid): array
    {
        $labels = [];
        preg_match_all('/^\s+(?:subgraph )?(\w+)(?:\(\[|\[\/|\{\{|>|\[)"([^"]*)"/m', $mermaid, $nodes, PREG_SET_ORDER);
        foreach ($nodes as [, $id, $label]) {
            // the first line, a closure by its file: "closure at App.php:29" → "App.php", "into App.php:22" → "into App.php"
            $labels[$id] = (string) preg_replace(['/^closure at /', '/:\d+$/'], '', explode('<br/>', $label)[0]);
        }
        preg_match_all('/^\s+(\w+) (?:-->|-\. "?([^"]*?)"? \.->) (\w+)$/m', $mermaid, $edges, PREG_SET_ORDER);
        $arrows = [];
        foreach ($edges as [, $from, $label, $to]) {
            $name = static fn (string $id): string => $labels[$id] ?? $id;
            $arrows[] = $label === '' ? $name($from) . ' --> ' . $name($to) : $name($from) . " -[$label]-> " . $name($to);
        }

        return $arrows;
    }
}

final readonly class Word
{
    public function __construct(public string $value)
    {
    }
}

final readonly class Empty_ implements \Pipeline\DomainError
{
}

final readonly class Long implements \Pipeline\DomainError
{
}
