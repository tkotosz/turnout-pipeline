<?php

declare(strict_types=1);

namespace Turnout\Pipeline;

/**
 * A domain error: what a step returns instead of its value when something expected goes wrong
 * (a user already exists, a request is invalid). It is a value, not an exception: it travels on
 * the error track until a handler that names it recovers from it.
 */
interface DomainError
{
}
