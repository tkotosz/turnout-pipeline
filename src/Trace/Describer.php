<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Trace;

/**
 * Tells a recorder what an object holds, when its public fields do not: an object keeping its data
 * private (an HTTP request: its method, URI, headers, body). Asked only when values are kept, for
 * each object, before its public fields are read; the first describer giving data wins.
 */
interface Describer
{
    /**
     * The object as data, field by field (values may be objects again: they are described in
     * turn); null when it is not one this describer knows. Fields named like a secret are masked
     * after, by the recorder.
     *
     * @return array<string, mixed>|null
     */
    public function describe(object $value): ?array;
}
