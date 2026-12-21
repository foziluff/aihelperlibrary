<?php

namespace Foziluff\AiHelper\Support;

use Closure;
use Throwable;

/**
 * @internal the `onText` callback of one request: whether the user has seen text, and what the callback
 * threw (an error of your code, never taken for a broken answer). Made per request, never shared.
 */
final class TextCallback
{
    public bool $called = false;

    public ?Throwable $error = null;

    /** @param  Closure(string): void  $callback */
    public function __construct(private readonly Closure $callback) {}

    public function __invoke(string $text): void
    {
        $this->called = true;
        try {
            ($this->callback)($text);
        } catch (Throwable $e) {
            $this->error = $e;

            throw $e;
        }
    }
}
