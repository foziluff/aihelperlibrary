<?php

namespace Foziluff\AiHelper\Exceptions;

/** The previous answer to the same user is still streaming (429 `in_progress`): one answer at a time per user. */
class AiHelperInProgressException extends AiHelperException
{
    protected const string MESSAGE = 'AIHelper is still answering the previous question of this user.';

    protected const bool RETRYABLE = true;
}
