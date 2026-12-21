<?php

namespace Foziluff\AiHelper\Exceptions;

/** The model provider does not serve the country of the AIHelper server (503 `region`): its administrator sets a proxy or a relay. */
class AiHelperRegionException extends AiHelperException
{
    protected const string MESSAGE = 'The model provider does not serve the AIHelper server region.';
}
