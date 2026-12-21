<?php

namespace Foziluff\AiHelper\Exceptions;

use RuntimeException;

/**
 * Thrown by a function's handler to refuse the call: the message goes to the model as the result
 * (`{"error": "…"}`), so write it for the model, in English, without secrets. Any other exception of a
 * handler is reported and the model gets a neutral refusal.
 */
class ToolRefusedException extends RuntimeException {}
