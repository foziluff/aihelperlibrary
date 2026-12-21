<?php

namespace Foziluff\AiHelper\Exceptions;

/**
 * AIHelper refused the request as filled in (422 `invalid`), or the message is empty or over 4000 characters
 * (checked before sending). `errors` holds the fields and Laravel's messages, as AIHelper sent them.
 */
class AiHelperInvalidRequestException extends AiHelperException
{
    protected const string MESSAGE = 'AIHelper rejected the request as invalid.';

    /** @param  array<string, list<string>>  $errors */
    public function __construct(public readonly array $errors = [])
    {
        parent::__construct();
    }
}
