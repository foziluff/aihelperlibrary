<?php

namespace Foziluff\AiHelper\Exceptions;

/** The project is disabled in the AIHelper admin panel (403 `project_disabled`). */
class AiHelperProjectDisabledException extends AiHelperException
{
    protected const string MESSAGE = 'The AIHelper project is disabled.';
}
