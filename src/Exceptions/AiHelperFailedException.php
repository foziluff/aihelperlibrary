<?php

namespace Foziluff\AiHelper\Exceptions;

/** The model failed for another reason (502 `failed`), after the retries. */
class AiHelperFailedException extends AiHelperException
{
    protected const string MESSAGE = 'The AIHelper model request failed.';

    protected const bool RETRYABLE = true;
}
