<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\NoThrow;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Rules\Rule;

/**
 * @internal A method declaring it throws nothing (or the `__invoke` of a class marked NoThrow) checked: see NoThrowCheck.
 *
 * @implements Rule<MethodReturnStatementsNode>
 */
final readonly class NoThrowMethodRule implements Rule
{
    public function __construct(private NoThrowCheck $check, private Markers $markers)
    {
    }

    public function getNodeType(): string
    {
        return MethodReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        $method = $node->getClassMethod();
        $marker = $this->markers->onNode($method->attrGroups, $method->getDocComment()?->getText())
            ?? ($node->getMethodName() === '__invoke' ? $this->markers->inAttributes($class->getAttributes()) : null);

        return $marker !== null ? $this->check->check($class->getName() . '::' . $node->getMethodName() . '()', $marker, $node->getStatementResult()->getThrowPoints()) : [];
    }
}
