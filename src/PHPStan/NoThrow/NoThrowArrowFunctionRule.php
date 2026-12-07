<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\NoThrow;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @internal An arrow function declaring it throws nothing checked by what it is written with: PHPStan does not tell
 * where in an arrow function an exception can come from, so a marked one may not call anything,
 * throw or divide. Anything more: a closure or a class, whose claim is checked call by call. (A
 * match not covering every value is reported by PHPStan itself.)
 *
 * @implements Rule<Expr\ArrowFunction>
 */
final readonly class NoThrowArrowFunctionRule implements Rule
{
    private const array MAY_THROW = [
        Expr\FuncCall::class => 'calls a function',
        Expr\MethodCall::class => 'calls a method',
        Expr\NullsafeMethodCall::class => 'calls a method',
        Expr\StaticCall::class => 'calls a method',
        Expr\New_::class => 'creates an object (its constructor runs)',
        Expr\Throw_::class => 'throws',
        Expr\BinaryOp\Div::class => 'divides (by zero throws)',
        Expr\BinaryOp\Mod::class => 'divides (by zero throws)',
        Expr\AssignOp\Div::class => 'divides (by zero throws)',
        Expr\AssignOp\Mod::class => 'divides (by zero throws)',
        Expr\Include_::class => 'includes a file',
        Expr\Eval_::class => 'evaluates code',
    ];

    public function getNodeType(): string
    {
        return Expr\ArrowFunction::class;
    }

    public function __construct(private Markers $markers)
    {
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $marker = $this->markers->onClosure($node, $scope);
        if ($marker === null) {
            return [];
        }
        $errors = [];
        foreach (new NodeFinder()->find($node->expr, static fn (Node $inner): bool => isset(self::MAY_THROW[$inner::class])) as $inner) {
            $errors[] = RuleErrorBuilder::message(sprintf('The arrow function is %s but %s. PHPStan cannot check an arrow function call by call: use a closure, or a class.', $marker, self::MAY_THROW[$inner::class]))
                ->line($inner->getStartLine())
                ->identifier('pipeline.noThrow.arrowFunction')
                ->build();
        }

        return $errors;
    }
}
