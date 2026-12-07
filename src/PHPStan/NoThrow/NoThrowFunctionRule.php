<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\NoThrow;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\FunctionReturnStatementsNode;
use PHPStan\Rules\Rule;

/**
 * @internal A function declaring it throws nothing checked: see NoThrowCheck.
 *
 * @implements Rule<FunctionReturnStatementsNode>
 */
final readonly class NoThrowFunctionRule implements Rule
{
    public function __construct(private NoThrowCheck $check, private Markers $markers)
    {
    }

    public function getNodeType(): string
    {
        return FunctionReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $function = $node->getFunction();
        $marker = $this->markers->onNode($function->attrGroups, $function->getDocComment()?->getText());

        return $marker !== null ? $this->check->check($node->getFunctionReflection()->getName() . '()', $marker, $node->getStatementResult()->getThrowPoints()) : [];
    }
}
