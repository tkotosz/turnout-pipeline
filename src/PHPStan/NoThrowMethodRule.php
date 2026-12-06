<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Rules\Rule;
use Pipeline\NoThrow;

/**
 * A method marked NoThrow (or the `__invoke` of a class marked NoThrow) checked: see NoThrowCheck.
 *
 * @implements Rule<MethodReturnStatementsNode>
 */
final readonly class NoThrowMethodRule implements Rule
{
    public function __construct(private NoThrowCheck $check)
    {
    }

    public function getNodeType(): string
    {
        return MethodReturnStatementsNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        $claimed = Marked::inGroups($node->getClassMethod()->attrGroups)
            || ($node->getMethodName() === '__invoke' && $class->getNativeReflection()->getAttributes(NoThrow::class) !== []);

        return $claimed ? $this->check->check($class->getName() . '::' . $node->getMethodName() . '()', $node->getStatementResult()->getThrowPoints()) : [];
    }
}
