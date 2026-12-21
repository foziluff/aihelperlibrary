<?php

namespace Foziluff\AiHelper\Exceptions;

/** The project has no model provider or no prompt in AIHelper (503 `not_configured`): a task for its administrator. */
class AiHelperProjectNotConfiguredException extends AiHelperException
{
    protected const string MESSAGE = 'The AIHelper project has no model provider or prompt.';
}
