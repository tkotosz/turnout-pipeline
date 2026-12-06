<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\ClosureReturnStatementsNode;
use PHPStan\Rules\Rule;

/**
 * A closure marked NoThrow checked: see NoThrowCheck.
 *
 * @implements Rule<ClosureReturnStatementsNode>
 */
final readonly class NoThrowClosureRule implements Rule
{
    public function __construct(private NoThrowCheck $check)
    {
    }

    public function getNodeType(): string
    {
        return ClosureReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return Marked::inGroups($node->getClosureExpr()->attrGroups)
            ? $this->check->check('The closure', $node->getStatementResult()->getThrowPoints())
            : [];
    }
}
