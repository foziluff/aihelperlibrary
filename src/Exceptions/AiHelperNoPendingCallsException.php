<?php

namespace Foziluff\AiHelper\Exceptions;

/** No function calls wait for results (409 `no_pending_calls`): they expired (10 minutes), were answered already, or a new question replaced them. */
class AiHelperNoPendingCallsException extends AiHelperException
{
    protected const string MESSAGE = 'AIHelper has no function calls waiting for results.';
}
