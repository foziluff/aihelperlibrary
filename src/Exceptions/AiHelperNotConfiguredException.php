<?php

namespace Foziluff\AiHelper\Exceptions;

/** The token is not set (AIHELPER_TOKEN, withToken()), or the URL is not https (http only for this machine). No request is sent. */
class AiHelperNotConfiguredException extends AiHelperException
{
    protected const string MESSAGE = 'AIHelper is not configured: no token, or the URL is not https.';
}
