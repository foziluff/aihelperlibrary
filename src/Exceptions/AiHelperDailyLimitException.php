<?php

namespace Foziluff\AiHelper\Exceptions;

/** The daily limit of questions or the daily token budget is reached (429 `daily_limit`): passes tomorrow. */
class AiHelperDailyLimitException extends AiHelperException
{
    protected const string MESSAGE = 'The AIHelper daily limit is reached.';
}
