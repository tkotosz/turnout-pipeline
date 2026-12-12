<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use PhpToken;
use ReflectionFunctionAbstract;
use ReflectionMethod;

/**
 * @internal Class names in a type as a file writes them (`ConfirmDeletion|Deleted`), resolved as
 * PHP resolves them: by the file's `use` imports, else in its namespace. A name naming no class or
 * interface that way (`int`, `list`, a template type) is kept as written.
 */
final class Names
{
    /** @var array<string, array<string, string>> by file: its imports, alias in lower case → full name */
    private static array $imports = [];

    /** @var array<string, list<array{int, string}>> by file: its namespace declarations, line → name */
    private static array $namespaces = [];

    public static function resolved(string $type, ReflectionFunctionAbstract $function): string
    {
        $file = $function->getFileName();
        if ($file === false) {
            return $type;
        }
        $imports = self::$imports[$file] ??= self::imports($file);
        // PHP gives no namespace for a closure or an anonymous class's method: the file's, where it is written
        $namespace = match (true) {
            $function instanceof ReflectionMethod && !$function->getDeclaringClass()->isAnonymous()
                => $function->getDeclaringClass()->getNamespaceName(),
            !$function instanceof ReflectionMethod && !$function->isClosure() => $function->getNamespaceName(),
            default => self::namespaceAt($file, (int) $function->getStartLine()),
        };

        return (string) preg_replace_callback(
            '/(?<![\w\\\\-])\\\\?[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*(?![\w\\\\-])/',
            static fn (array $name): string => self::resolve($name[0], $namespace, $imports) ?? $name[0],
            $type,
        );
    }

    /** @param array<string, string> $imports */
    private static function resolve(string $name, string $namespace, array $imports): ?string
    {
        if (str_starts_with($name, '\\')) {
            $full = substr($name, 1);
        } else {
            $first = strtolower(explode('\\', $name)[0]);
            $full = isset($imports[$first])
                ? $imports[$first] . substr($name, strlen($first))
                : ($namespace === '' ? $name : "$namespace\\$name");
        }

        return class_exists($full) || interface_exists($full) ? $full : null;
    }

    /**
     * The class imports at the top of a file (`use A\B;`, `use A\B as C;`, `use A\{B, C as D};`),
     * not functions or constants, nor a trait used in a class or what a closure uses.
     *
     * @return array<string, string>
     */
    private static function imports(string $file): array
    {
        $code = @file_get_contents($file);
        if ($code === false) {
            return [];
        }
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn (PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $imports = [];
        $depth = 0;
        for ($i = 0, $count = count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];
            // `{`, also of `"{$value}"` (its text is `{` too), or `${`
            if ($token->text === '{' || $token->is(T_DOLLAR_OPEN_CURLY_BRACES)) {
                ++$depth;
            } elseif ($token->text === '}') {
                --$depth;
            }
            if ($depth > 0 || !$token->is(T_USE)) {
                continue;
            }
            // `use function`, `use const`; a closure's `use (...)`
            if (($tokens[$i + 1] ?? null)?->is([T_FUNCTION, T_CONST]) || ($tokens[$i + 1] ?? null)?->text === '(') {
                continue;
            }
            // up to the `;`: names, `as` aliases, a group in braces
            $prefix = '';
            $name = null;
            for (++$i; $i < $count && $tokens[$i]->text !== ';'; ++$i) {
                $t = $tokens[$i];
                if ($t->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING])) {
                    $name = ltrim($t->text, '\\');
                } elseif ($t->is(T_NS_SEPARATOR)) {
                    // the namespace of a group: `A\{B, C}`
                    $prefix = $name . '\\';
                    $name = null;
                } elseif ($t->is(T_AS)) {
                    $alias = $tokens[++$i]->text;
                    if ($name !== null) {
                        $imports[strtolower($alias)] = $prefix . $name;
                    }
                    $name = null;
                } elseif ($t->text === ',' || $t->text === '}') {
                    if ($name !== null) {
                        $imports[strtolower(self::last($name))] = $prefix . $name;
                    }
                    $name = null;
                    if ($t->text === '}') {
                        $prefix = '';
                    }
                }
            }
            // the last name of a plain import (a group's is taken at its `}`)
            if ($name !== null) {
                $imports[strtolower(self::last($name))] = $name;
            }
        }

        return $imports;
    }

    /** The namespace a file declares at a line: the last declaration before it, or none. */
    private static function namespaceAt(string $file, int $line): string
    {
        $namespace = '';
        foreach (self::$namespaces[$file] ??= self::namespaces($file) as [$at, $name]) {
            if ($at > $line) {
                break;
            }
            $namespace = $name;
        }

        return $namespace;
    }

    /**
     * The namespace declarations of a file (`namespace A\B;`, `namespace A\B { ... }`; `namespace {`
     * for the global one), in order.
     *
     * @return list<array{int, string}>
     */
    private static function namespaces(string $file): array
    {
        $code = @file_get_contents($file);
        if ($code === false) {
            return [];
        }
        $tokens = array_values(array_filter(
            PhpToken::tokenize($code),
            static fn (PhpToken $t): bool => !$t->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
        $namespaces = [];
        foreach ($tokens as $i => $token) {
            if (!$token->is(T_NAMESPACE)) {
                continue;
            }
            $next = $tokens[$i + 1] ?? null;
            if ($next?->is([T_NAME_QUALIFIED, T_STRING]) === true) {
                $namespaces[] = [$token->line, $next->text];
            } elseif ($next?->text === '{') {
                $namespaces[] = [$token->line, ''];
            }
        }

        return $namespaces;
    }

    private static function last(string $name): string
    {
        $at = strrpos($name, '\\');

        return $at === false ? $name : substr($name, $at + 1);
    }
}
