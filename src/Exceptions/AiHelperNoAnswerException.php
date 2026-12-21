<?php

namespace Foziluff\AiHelper\Exceptions;

/** The model answered nothing: blocked by its provider filters or empty (`no_answer`). Asking otherwise may help. */
class AiHelperNoAnswerException extends AiHelperException
{
    protected const string MESSAGE = 'The model gave an empty answer.';
}
