<?php

namespace Foziluff\AiHelper\Exceptions;

/** The model is overloaded or the provider quota is out (429 `busy`), after the retries of AIHelper itself. */
class AiHelperBusyException extends AiHelperException
{
    protected const string MESSAGE = 'The AIHelper model is overloaded.';

    protected const bool RETRYABLE = true;
}
