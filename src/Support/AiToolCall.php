<?php

namespace Foziluff\AiHelper\Support;

/**
 * A function the model asked for. AIHelper has already checked the arguments against the declaration:
 * only declared ones, of their type and bounds; a missing optional one is null.
 */
final readonly class AiToolCall
{
    /**
     * @param  string  $id  the call's id: its result goes back under it
     * @param  array<string, mixed>  $args
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $args = [],
    ) {}

    /** One argument; `$default` when it is missing or null. */
    public function arg(string $name, mixed $default = null): mixed
    {
        return $this->args[$name] ?? $default;
    }
}
