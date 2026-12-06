<?php

declare(strict_types=1);

namespace Pipeline\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\VerbosityLevel;
use Pipeline\Construct;

/**
 * `Construct::all(Into::class, name: $pipeline, …)`: every part is named after a constructor
 * parameter of the class, gives what that parameter takes, and every parameter without a default
 * has its part.
 *
 * @implements Rule<StaticCall>
 */
final class AllPartsRule implements Rule
{
    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->class instanceof Name || $scope->resolveName($node->class) !== Construct::class || !$node->name instanceof Identifier || $node->name->name !== 'all') {
            return [];
        }
        $args = $node->getArgs();
        $classes = $scope->getType($args[0]->value ?? throw new \LogicException('no class'))->getClassStringObjectType()->getObjectClassReflections();
        $class = $classes[0] ?? null;
        if ($class === null || !$class->hasConstructor()) {
            return [];
        }
        $parameters = [];
        foreach ($class->getConstructor()->getOnlyVariant()->getParameters() as $parameter) {
            $parameters[$parameter->getName()] = $parameter;
        }
        $errors = [];
        foreach (array_slice($args, 1) as $arg) {
            $name = $arg->name?->name;
            if ($name === null) {
                $errors[] = RuleErrorBuilder::message('Each part of all() is named after a constructor parameter of the class it joins into.')->identifier('pipeline.allUnnamed')->build();
                continue;
            }
            $parameter = $parameters[$name] ?? null;
            if ($parameter === null) {
                $errors[] = RuleErrorBuilder::message(sprintf('%s has no constructor parameter $%s for this part.', $class->getName(), $name))->identifier('pipeline.allUnknown')->build();
                continue;
            }
            unset($parameters[$name]);
            $value = Pipelines::types($scope->getType($arg->value))[1] ?? null;
            if ($value !== null && !$parameter->getType()->isSuperTypeOf($value)->yes()) {
                $errors[] = RuleErrorBuilder::message(sprintf(
                    'The part %s gives %s, but %s::__construct() takes %s for $%s.',
                    $name,
                    $value->describe(VerbosityLevel::typeOnly()),
                    $class->getName(),
                    $parameter->getType()->describe(VerbosityLevel::typeOnly()),
                    $name,
                ))->identifier('pipeline.allType')->build();
            }
        }
        foreach ($parameters as $name => $parameter) {
            if (!$parameter->isOptional()) {
                $errors[] = RuleErrorBuilder::message(sprintf('No part gives $%s of %s::__construct().', $name, $class->getName()))->identifier('pipeline.allMissing')->build();
            }
        }

        return $errors;
    }
}
