<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\VerbosityLevel;
use Pipeline\AllParts;
use Pipeline\ValidateAllParts;

/**
 * `Construct::all($a, $b)->into($combine)` and `validateAll(…)->into()`: the function takes one
 * parameter per part, in order, each taking what its part gives.
 *
 * @implements Rule<MethodCall>
 */
final class AllIntoRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || $node->name->name !== 'into') {
            return [];
        }
        $parts = $scope->getType($node->var);
        $combine = $node->getArgs()[0] ?? null;
        $class = null;
        foreach ([AllParts::class, ValidateAllParts::class] as $candidate) {
            $class = new ObjectType($candidate)->isSuperTypeOf($parts)->yes() ? $candidate : $class;
        }
        if ($class === null || $combine === null) {
            return [];
        }
        $construct = $class === AllParts::class ? 'all()' : 'validateAll()';
        $shapes = $parts->getTemplateType($class, 'TValues')->getConstantArrays();
        $acceptor = $scope->getType($combine->value)->getCallableParametersAcceptors($scope)[0] ?? null;
        if (count($shapes) !== 1 || $acceptor === null) {
            return [];
        }
        $values = $shapes[0]->getValueTypes();
        $parameters = $acceptor->getParameters();
        $errors = [];
        if (count($parameters) !== count($values)) {
            $errors[] = RuleErrorBuilder::message(sprintf('The combining function takes %d parameter(s), but %s has %d part(s): one parameter per part, in order.', count($parameters), $construct, count($values)))
                ->identifier('pipeline.allCount')
                ->build();
        }
        foreach ($values as $index => $value) {
            $parameter = $parameters[$index] ?? null;
            if ($parameter !== null && !$parameter->getType()->isSuperTypeOf($value)->yes()) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'Part %d of %s gives %s, but the combining function takes %s for $%s.',
                    $index + 1,
                    $construct,
                    $value->describe(VerbosityLevel::typeOnly()),
                    $parameter->getType()->describe(VerbosityLevel::typeOnly()),
                    $parameter->getName(),
                ))->identifier('pipeline.allType')->build();
            }
        }

        return $errors;
    }
}
