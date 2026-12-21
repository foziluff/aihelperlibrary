<?php

namespace Foziluff\AiHelper\Exceptions;

/** AIHelper is unreachable, timed out, broke the stream off or answered something undocumented (5xx, 404, malformed body), after the retries. */
class AiHelperUnavailableException extends AiHelperException
{
    protected const string MESSAGE = 'AIHelper is unavailable.';

    protected const bool RETRYABLE = true;
}
