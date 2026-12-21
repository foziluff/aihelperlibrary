<?php

namespace Foziluff\AiHelper\Exceptions;

/** The proxy or relay between AIHelper and the model provider refused or broke (503 `relay`). */
class AiHelperRelayException extends AiHelperException
{
    protected const string MESSAGE = 'The proxy or relay of AIHelper failed.';
}
