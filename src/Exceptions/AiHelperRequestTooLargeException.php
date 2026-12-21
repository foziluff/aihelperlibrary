<?php

namespace Foziluff\AiHelper\Exceptions;

/** The request body is over 1 MB (413 `too_large`); checked before sending. */
class AiHelperRequestTooLargeException extends AiHelperException
{
    protected const string MESSAGE = 'The AIHelper request is too large.';
}
