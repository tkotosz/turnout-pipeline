<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Tests;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use stdClass;
use Turnout\Schemas\Schemas;

/** The library's documents checked against their JSON Schemas (tkotosz/turnout-schemas). */
final class Documents
{
    /** @param array<string, mixed> $document a pipeline's or a run's document, before json_encode() */
    public static function assertValid(array $document): void
    {
        self::assertValidJson(json_encode($document, JSON_THROW_ON_ERROR));
    }

    /** A document as written to a file. */
    public static function assertValidJson(string $json): void
    {
        $data = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        $format = $data instanceof stdClass && is_string($data->format ?? null) ? $data->format : '';
        $file = Schemas::of($format);
        Assert::assertNotNull($file, "a document of a known format, not \"$format\"");
        $schema = json_decode((string) file_get_contents($file), false, flags: JSON_THROW_ON_ERROR);
        Assert::assertInstanceOf(stdClass::class, $schema);
        $error = new Validator()->validate($data, $schema)->error();

        Assert::assertNull(
            $error,
            $error === null ? '' : "$format: " . json_encode(
                new ErrorFormatter()->formatKeyed($error),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ),
        );
    }
}
