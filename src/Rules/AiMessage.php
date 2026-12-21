<?php

namespace Foziluff\AiHelper\Rules;

use Closure;
use Foziluff\AiHelper\Support\Limits;
use Illuminate\Contracts\Validation\ValidationRule;

/** A question AIHelper takes: `'question' => ['required', 'string', new AiMessage]`. */
class AiMessage implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Limits::fitsMessage($value)) {
            $fail('The :attribute must be 1-4000 characters.')->translate();
        }
    }
}
