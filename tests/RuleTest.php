<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Rules\AiMessage;
use Illuminate\Support\Facades\Validator;

class RuleTest extends TestCase
{
    public function test_the_rule_takes_what_aihelper_takes(): void
    {
        $passes = fn (mixed $value) => Validator::make(['question' => $value], ['question' => ['required', new AiMessage]])->passes();

        $this->assertTrue($passes('How many sales?'));
        $this->assertTrue($passes(str_repeat('я', 4_000)));
        $this->assertFalse($passes(str_repeat('я', 4_001)));
        $this->assertFalse($passes('   '));
        $this->assertFalse($passes(['not', 'text']));
    }

    public function test_the_message_is_english_and_translatable(): void
    {
        $validator = Validator::make(['question' => str_repeat('a', 4_001)], ['question' => ['required', new AiMessage]]);

        $this->assertSame('The question must be 1-4000 characters.', $validator->errors()->first('question'));
    }
}
