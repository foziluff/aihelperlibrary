<?php

namespace Foziluff\AiHelper\Exceptions;

/** The token is wrong, revoked or of a deleted project (401 `invalid_token`). */
class AiHelperTokenRejectedException extends AiHelperException
{
    protected const string MESSAGE = 'AIHelper rejected the token.';
}
