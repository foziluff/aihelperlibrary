<?php

namespace Foziluff\AiHelper\Support;

use Stringable;

/**
 * What the model answered: its text and the calls of your functions it waits for results of.
 * Calls go back with their results in AiHelper::reply(); questions go on in the same `conversation`.
 */
final readonly class AiAnswer implements Stringable
{
    /**
     * @param  string  $conversation  the UUID of the conversation: AIHelper keeps its history (10 pairs, 2 hours)
     * @param  string  $userId  whom the answer is for
     * @param  list<AiToolCall>  $calls  empty when the answer is complete
     */
    public function __construct(
        public string $conversation,
        public string $userId,
        public string $text = '',
        public array $calls = [],
    ) {}

    /** Whether the model waits for function results (otherwise the answer is complete). */
    public function hasCalls(): bool
    {
        return $this->calls !== [];
    }

    /** The first call of the function, or null. */
    public function call(string $name): ?AiToolCall
    {
        foreach ($this->calls as $call) {
            if ($call->name === $name) {
                return $call;
            }
        }

        return null;
    }

    /**
     * The call when the model answered with exactly one call, of this function: a verdict, a
     * classification, extracted fields. Anything else (no call, another function, two calls) is null.
     */
    public function onlyCall(string $name): ?AiToolCall
    {
        return count($this->calls) === 1 && $this->calls[0]->name === $name ? $this->calls[0] : null;
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
