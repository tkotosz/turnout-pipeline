<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\NoThrow;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Rules\Rule;

/**
 * @internal A closure declaring it throws nothing checked: see NoThrowCheck.
 *
 * @implements Rule<ClosureReturnStatementsNode>
 */
final readonly class NoThrowClosureRule implements Rule
{
    public function __construct(private NoThrowCheck $check, private Markers $markers)
    {
    }

    public function getNodeType(): string
    {
        return ClosureReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $marker = $this->markers->onClosure($node->getClosureExpr(), $scope);

        return $marker !== null ? $this->check->check('The closure', $marker, $node->getStatementResult()->getThrowPoints()) : [];
    }
}
