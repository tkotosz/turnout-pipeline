<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Trace;

use Throwable;
use Turnout\Pipeline\BrokenPipe;
use Turnout\Pipeline\DomainError;
use Turnout\Pipeline\Export\Files;
use Turnout\Pipeline\Internal\ClassName;

/**
 * @internal What a trace keeps of a value: its type (a class's short name, `list(3)`, `string`),
 * whether it is a domain error, and, only when values are kept, a short text of it (a scalar, an
 * exception's message) and the whole of it as data. Values may be personal data: they are left
 * out unless asked for, and what is named like a secret is kept as `***`.
 *
 * An exception, or a BrokenPipe, is kept with where it was thrown (`at`), values or not: a place
 * in the code is not personal data. Thrown in an installed package (under `vendor/`), it also
 * gives where the project's own code called into it (`from`): the nearest place of its stack
 * trace outside `vendor/`. With a root, the files are given relative to it (as a pipeline's
 * export gives its steps'), and a place outside the project is left out; without one, as PHP
 * gave them.
 *
 * An object is read from its public fields, or from what a describer makes of it (an object
 * keeping its data private, an HTTP request: its method, URI, headers, body).
 *
 * @phpstan-type Thrown array{file: string, line: int, from?: array{file: string, line: int}}
 */
final readonly class Summary
{
    /** what a secret is kept as */
    public const string MASKED = '***';

    private const int LONGEST = 90;

    /** how long a string is shown in the short text */
    private const int QUOTED = 40;

    /** how many fields of an object are shown */
    private const int FIELDS = 3;

    /** the whole value, as data: how deep, how many items of a list or fields of an object, how long a string */
    private const int DEPTH = 5;
    private const int ITEMS = 50;
    private const int CHARACTERS = 1000;

    /** @var list<string> the secret words, lowercase, letters and digits only */
    private array $secrets;

    /**
     * @param list<Describer> $describers asked in turn about an object, before its public fields
     * @param list<string> $secrets words of names whose values are kept as `***` (`token`:
     *                              `access_token`, `X-Token`, `csrfToken`), any case, `-` and `_` ignored
     * @param string|null $root the project's folder: where an exception was thrown, given relative to it
     */
    public function __construct(
        private bool $values = false,
        private array $describers = [],
        array $secrets = [],
        private ?string $root = null,
    ) {
        $this->secrets = array_values(array_filter(
            array_map(self::normal(...), $secrets),
            static fn (string $s): bool => $s !== '',
        ));
    }

    /**
     * @param bool $secret the value as a whole is a secret (a step named so gave it): its type only
     * @return array{type: string, error?: true, broken?: true, at?: Thrown, text?: string, full?: mixed}
     */
    public function of(mixed $value, bool $secret = false): array
    {
        $summary = ['type' => self::type($value)];
        if ($value instanceof DomainError) {
            $summary['error'] = true;
        }
        if ($value instanceof BrokenPipe) {
            $summary['broken'] = true;
            $summary['type'] = 'BrokenPipe: ' . ClassName::short($value->exception::class);
        }
        $exception = $value instanceof BrokenPipe ? $value->exception : $value;
        $at = $exception instanceof Throwable ? $this->at($exception) : null;
        if ($at !== null) {
            $summary['at'] = $at;
        }
        if ($this->values) {
            if ($secret) {
                return $summary + ['text' => self::MASKED, 'full' => self::MASKED];
            }
            $text = $this->text($value, 2);
            if ($text !== null) {
                $summary['text'] = self::cut($text, self::LONGEST);
            }
            $summary['full'] = $this->full($value, self::DEPTH);
        }

        return $summary;
    }

    /**
     * Where an exception was thrown; thrown in an installed package, with the nearest place of its
     * stack trace outside `vendor/` (`from`). Null when it has no place in the project.
     *
     * @return Thrown|null
     */
    private function at(Throwable $exception): ?array
    {
        $at = $this->place($exception->getFile(), $exception->getLine());
        if ($at === null || !self::installed($at['file'], $this->root !== null)) {
            return $at;
        }
        foreach ($exception->getTrace() as $frame) {
            $from = isset($frame['file']) ? $this->place($frame['file'], $frame['line'] ?? 0) : null;
            if ($from !== null && !self::installed($from['file'], $this->root !== null)) {
                return $at + ['from' => $from];
            }
        }

        return $at;
    }

    /** @return array{file: string, line: int}|null */
    private function place(string $file, int $line): ?array
    {
        if ($file === '') {
            return null;
        }
        $file = $this->root === null ? $file : Files::relative($file, $this->root);

        return $file === null ? null : ['file' => $file, 'line' => $line];
    }

    /** Whether a file is in an installed package: in `vendor/`, at the root's top when it is relative to one. */
    private static function installed(string $file, bool $relative): bool
    {
        $file = str_replace('\\', '/', $file);

        return $relative ? str_starts_with($file, 'vendor/') : str_contains($file, '/vendor/');
    }

    /** Whether a name (a field, a key, a header, a step) says its value is a secret. */
    public function isSecret(string $name): bool
    {
        $name = self::normal($name);

        return $name !== ''
            && array_any($this->secrets, static fn (string $secret): bool => str_contains($name, $secret));
    }

    /**
     * The value as people read it, short: a string quoted, a number, an object as its class and
     * its first fields (`Response(status: 409, body: "taken")`), a list by its length; an
     * exception (or a BrokenPipe) as its message. Objects inside are shown down to a depth.
     */
    private function text(mixed $value, int $depth): ?string
    {
        return match (true) {
            $value instanceof BrokenPipe => $value->exception->getMessage(),
            $value instanceof Throwable => $value->getMessage(),
            is_string($value) => '"' . self::cut($value, self::QUOTED) . '"',
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_array($value) => self::type($value),
            is_object($value) => $this->object($value, $depth),
            default => null,
        };
    }

    /**
     * The whole value as data (for JSON): scalars as they are, a list or an array by its items,
     * an object as `{"@": its class, field: …}` (its fields), an exception by its class and
     * message; down to a depth, a number of items, a length of string (cut: `…`). A field or a
     * key named like a secret: `***`.
     */
    private function full(mixed $value, int $depth): mixed
    {
        if (is_string($value)) {
            return self::cut($value, self::CHARACTERS);
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof Throwable) {
            return ['@' => $value::class, 'message' => self::cut($value->getMessage(), self::CHARACTERS)];
        }
        if ($depth === 0) {
            return is_object($value) ? ['@' => ClassName::short($value::class), '…' => true] : self::type($value);
        }
        if (is_array($value)) {
            return $this->items($value, [], $depth);
        }
        if (is_object($value)) {
            return $this->items($this->fields($value), ['@' => ClassName::short($value::class)], $depth);
        }

        return get_debug_type($value);
    }

    /**
     * @param array<array-key, mixed> $items
     * @param array<array-key, mixed> $into
     * @return array<array-key, mixed>
     */
    private function items(array $items, array $into, int $depth): array
    {
        foreach (array_slice($items, 0, self::ITEMS, true) as $key => $item) {
            $into[$key] = is_string($key) && $this->isSecret($key) ? self::MASKED : $this->full($item, $depth - 1);
        }
        if (count($items) > self::ITEMS) {
            $into['…'] = (count($items) - self::ITEMS) . ' more';
        }

        return $into;
    }

    private function object(object $value, int $depth): string
    {
        $class = ClassName::short($value::class);
        if ($depth === 0) {
            return $class;
        }
        $all = $this->fields($value);
        $fields = [];
        foreach (array_slice($all, 0, self::FIELDS, true) as $name => $field) {
            $fields[] = "$name: " . (
                $this->isSecret((string) $name)
                    ? self::MASKED
                    : ($this->text($field, $depth - 1) ?? get_debug_type($field))
            );
        }
        $more = count($all) > self::FIELDS ? ', …' : '';

        return $fields === [] ? $class : "$class(" . implode(', ', $fields) . "$more)";
    }

    /**
     * An object's fields: what the first describer that knows it makes of it, or its public fields.
     *
     * @return array<array-key, mixed>
     */
    private function fields(object $value): array
    {
        foreach ($this->describers as $describer) {
            try {
                $described = $describer->describe($value);
            } catch (Throwable) {
                // a describer failing leaves the value to the next one, or its public fields
                continue;
            }
            if ($described !== null) {
                return $described;
            }
        }

        return get_object_vars($value);
    }

    private static function type(mixed $value): string
    {
        return match (true) {
            is_object($value) => ClassName::short($value::class),
            is_array($value) => (array_is_list($value) ? 'list' : 'array') . '(' . count($value) . ')',
            default => get_debug_type($value),
        };
    }

    /** A string of at most that many characters: a longer one cut, ending with `…`. */
    private static function cut(string $text, int $characters): string
    {
        return mb_strlen($text) > $characters ? mb_substr($text, 0, $characters - 1) . '…' : $text;
    }

    private static function normal(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($name));
    }
}
