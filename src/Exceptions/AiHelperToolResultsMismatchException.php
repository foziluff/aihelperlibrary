<?php

namespace Foziluff\AiHelper\Exceptions;

/** Exactly one result per waiting call is needed (422 `tool_results_mismatch`); checked before sending too. */
class AiHelperToolResultsMismatchException extends AiHelperException
{
    protected const string MESSAGE = 'The function results do not match the calls.';
}
