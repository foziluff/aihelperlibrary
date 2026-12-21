<?php

namespace Foziluff\AiHelper\Exceptions;

/** AIHELPER_TOKEN is not set, or AIHELPER_URL is not https (http only for this machine). No request is sent. */
class AiHelperNotConfiguredException extends AiHelperException
{
    protected const string MESSAGE = 'AIHelper is not configured: set AIHELPER_TOKEN and an https AIHELPER_URL.';
}
