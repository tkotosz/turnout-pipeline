<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use Pipeline\Construct;

/**
 * The parts of `Construct::all()` and `validateAll()` are named: `all(user: $findUser, orders:
 * $findOrders)`. Their values go on by name; a part given by position is refused at runtime.
 *
 * @implements Rule<StaticCall>
 */
final class AllNamedRule implements Rule
{
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || !in_array($node->name->name, ['all', 'validateAll'], true) || !$node->class instanceof Node\Name) {
            return [];
        }
        if (!new ObjectType(Construct::class)->isSuperTypeOf(new ObjectType($scope->resolveName($node->class)))->yes()) {
            return [];
        }
        $construct = $node->name->name;
        $errors = [];
        foreach ($node->getArgs() as $index => $arg) {
            if ($arg->name === null && !$arg->unpack) {
                $errors[] = RuleErrorBuilder::message(sprintf('Part %d of %s() has no name: name every part, as in %s(user: $findUser, orders: $findOrders).', $index + 1, $construct, $construct))
                    ->identifier('pipeline.allNamed')
                    ->build();
            }
        }

        return $errors;
    }
}
