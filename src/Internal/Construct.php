<?php

declare(strict_types=1);

namespace Turnout\Pipeline\Internal;

use Tkotosz\Types\Type;

/**
 * @internal A stage a construct makes (choose, each, all, validateAll, validateEach, answering): first in
 * its pipeline, it gives that pipeline its name and what it takes, read from the pipelines it
 * holds (so they are read again once those are resolved).
 */
interface Construct extends Stage
{
    public function name(): string;

    /** @return Type<mixed> */
    public function inputType(): Type;
}
