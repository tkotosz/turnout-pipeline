<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Rules\Rule;

/**
 * A function marked NoThrow checked: see NoThrowCheck.
 *
 * @implements Rule<FunctionReturnStatementsNode>
 */
final readonly class NoThrowFunctionRule implements Rule
{
    public function __construct(private NoThrowCheck $check)
    {
    }

    public function getNodeType(): string
    {
        return FunctionReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return Marked::inGroups($node->getFunction()->attrGroups)
            ? $this->check->check($node->getFunctionReflection()->getName() . '()', $node->getStatementResult()->getThrowPoints())
            : [];
    }
}
