<?php

namespace Foziluff\AiHelper\Exceptions;

/** A per-minute limit of the project or of the user is reached, or every answer slot of the project is taken (429 `rate_limited`). */
class AiHelperRateLimitedException extends AiHelperException
{
    protected const string MESSAGE = 'The AIHelper per-minute limit is reached.';

    protected const bool RETRYABLE = true;
}
