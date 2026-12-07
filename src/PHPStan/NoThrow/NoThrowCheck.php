<?php

declare(strict_types=1);

namespace Pipeline\PHPStan\NoThrow;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\ThrowPoint;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\VerbosityLevel;

/**
 * @internal A claim that code throws nothing (a configured attribute, or `@throws void`) checked
 * against PHPStan's throw points: every place in a body an exception can come from. Reported: an
 * explicit throw (a `throw`, or a call whose `@throws`, or PHP's stubs, name an exception: `intdiv`,
 * division by what may be zero, `json_decode` with the throw flag), and a call into code that does
 * not declare it throws nothing. PHP's built-in functions are trusted (a setting): their stubs name
 * what they really throw.
 */
final readonly class NoThrowCheck
{
    public function __construct(private ReflectionProvider $reflection, private Markers $markers, private bool $trustBuiltins)
    {
    }

    /**
     * @param array<ThrowPoint> $points
     * @return list<IdentifierRuleError>
     */
    public function check(string $what, string $marker, array $points): array
    {
        $errors = [];
        foreach ($points as $point) {
            if ($point->isExplicit()) {
                $errors[] = RuleErrorBuilder::message(sprintf('%s is %s but throws %s.', $what, $marker, $point->getType()->describe(VerbosityLevel::typeOnly())))
                    ->line($point->getNode()->getStartLine())
                    ->identifier('pipeline.noThrow.throws')
                    ->build();
            } elseif (self::callsAClosure($point)) {
                $errors[] = RuleErrorBuilder::message(sprintf('%s is %s but calls a closure: what the closure calls cannot be checked from where it is called; use a method declaring it throws nothing.', $what, $marker))
                    ->line($point->getNode()->getStartLine())
                    ->identifier('pipeline.noThrow.closureCall')
                    ->build();
            } elseif (!$this->trusted($point)) {
                $errors[] = RuleErrorBuilder::message(sprintf('%s is %s but calls %s, which does not say it throws nothing (%s).', $what, $marker, self::callee($point), $this->markers->listed()))
                    ->line($point->getNode()->getStartLine())
                    ->identifier('pipeline.noThrow.mayThrow')
                    ->build();
            }
        }

        // one report per place and message: PHPStan may give the same call more than one throw point
        $unique = [];
        foreach ($errors as $error) {
            $unique[$error->getLine() . ' ' . $error->getMessage()] ??= $error;
        }

        return array_values($unique);
    }

    /** A closure (a value) called: its body was checked, if at all, where it was written. */
    private static function callsAClosure(ThrowPoint $point): bool
    {
        $call = $point->getNode();
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Expr) {
            return false;
        }
        foreach ($point->getScope()->getType($call->name)->getObjectClassReflections() as $class) {
            if ($class->getName() === \Closure::class) {
                return true;
            }
        }

        return false;
    }

    /** A call to let pass: into a NoThrow callee, or (the setting) into one of PHP's built-in functions. */
    private function trusted(ThrowPoint $point): bool
    {
        $call = $point->getNode();
        $scope = $point->getScope();
        if ($call instanceof Expr\FuncCall && $call->name instanceof Node\Name && $this->reflection->hasFunction($call->name, $scope)) {
            $function = $this->reflection->getFunction($call->name, $scope);

            return ($this->trustBuiltins && $function->isBuiltin()) || $this->markers->inAttributes($function->getAttributes()) !== null;
        }
        if ($call instanceof Expr\FuncCall && $call->name instanceof Expr) {
            // an invokable object called: PHPStan also gives the call to its __invoke, which is
            // checked there (marked or not); this point is the same call
            $classes = $scope->getType($call->name)->getObjectClassReflections();

            return $classes !== [] && array_all($classes, static fn ($class): bool => $class->hasMethod('__invoke'));
        }
        if ($call instanceof Expr\New_ && $call->class instanceof Node\Name) {
            $class = $scope->resolveName($call->class);
            if (!$this->reflection->hasClass($class)) {
                return false;
            }
            $reflection = $this->reflection->getClass($class);
            if (!$reflection->hasConstructor()) {
                return true;
            }
            $constructor = $reflection->getConstructor();

            return ($this->trustBuiltins && $constructor->isBuiltin() === true) || $this->markers->inAttributes($constructor->getAttributes()) !== null;
        }
        if (($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall) && $call->name instanceof Node\Identifier) {
            $on = match (true) {
                $call instanceof Expr\MethodCall => $scope->getType($call->var),
                $call->class instanceof Node\Name => new ObjectType($scope->resolveName($call->class)),
                default => null,
            };
            $classes = $on?->getObjectClassReflections() ?? [];
            foreach ($classes as $class) {
                if (!$class->hasMethod($call->name->toString())) {
                    return false;
                }
                $method = $class->getMethod($call->name->toString(), $scope);
                if (!(($this->trustBuiltins && $method->isBuiltin() === true) || $this->markers->inAttributes($method->getAttributes()) !== null)) {
                    return false;
                }
            }

            return $classes !== [];
        }

        return false;
    }

    private static function callee(ThrowPoint $point): string
    {
        $call = $point->getNode();

        return match (true) {
            $call instanceof Expr\FuncCall && $call->name instanceof Node\Name => $call->name->toString() . '()',
            $call instanceof Expr\New_ && $call->class instanceof Node\Name => 'new ' . $call->class->toString() . '()',
            ($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall) && $call->name instanceof Node\Identifier => $call->name->toString() . '()',
            default => 'code',
        };
    }
}
