<?php

namespace Foziluff\AiHelper\Support;

use Stringable;

/**
 * What the model answered: its text and, when it asked for functions that have no handler, those calls.
 * Calls come back in AiHelper::reply() with their results; text questions go on in the same
 * `conversation`.
 */
final readonly class AiAnswer implements Stringable
{
    /**
     * @param  string  $conversation  the UUID of the conversation: AIHelper keeps its history (10 pairs, 2 hours)
     * @param  string  $userId  whom the answer is for
     * @param  list<AiToolCall>  $calls  functions the model waits for results of; empty when the answer is complete
     * @param  array<string, mixed>  $handled  results the handlers already gave in this turn, by call id
     * @param  list<Tool>  $tools  the functions of the question, for the turns after reply()
     */
    public function __construct(
        public string $conversation,
        public string $userId,
        public string $text = '',
        public array $calls = [],
        private array $handled = [],
        private array $tools = [],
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
     * The call when the model answered with exactly one call, of this function: a verdict, a classification.
     * Anything else (text only, another function, two calls) is null.
     */
    public function onlyCall(string $name): ?AiToolCall
    {
        return count($this->calls) === 1 && $this->handled === [] && $this->calls[0]->name === $name ? $this->calls[0] : null;
    }

    /**
     * @internal results the handlers gave, sent along with yours by reply()
     *
     * @return array<string, mixed>
     */
    public function handled(): array
    {
        return $this->handled;
    }

    /**
     * @internal the functions of the question, for the turns after reply()
     *
     * @return list<Tool>
     */
    public function tools(): array
    {
        return $this->tools;
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
