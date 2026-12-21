<?php

namespace Foziluff\AiHelper\Exceptions;

use RuntimeException;

/**
 * Any question AIHelper did not answer. The exception class tells the reason: catch the concrete class and
 * show the user your own text, in your project's language. getMessage() is for logs.
 */
abstract class AiHelperException extends RuntimeException
{
    protected const string MESSAGE = 'AIHelper did not answer.';

    /** Whether the same request may pass later by itself (a limit, an overload, an outage). */
    protected const bool RETRYABLE = false;

    public function __construct()
    {
        parent::__construct(static::MESSAGE);
    }

    /**
     * Whether asking again later may pass: a queue job releases itself, a page says "try again in a minute".
     * The library has already retried by then.
     */
    public function retryable(): bool
    {
        return static::RETRYABLE;
    }
}
