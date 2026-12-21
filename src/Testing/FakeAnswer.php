<?php

namespace Foziluff\AiHelper\Testing;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;

/**
 * Answers of AIHelper for `Http::fake()`, in its NDJSON format:
 *
 *     Http::fake(['*' => FakeAnswer::call('verdict', ['decision' => 'approve'])]);
 */
final class FakeAnswer
{
    private const array HEADERS = ['Content-Type' => 'application/x-ndjson; charset=UTF-8'];

    /** A text answer, in pieces as the model streams it. */
    public static function text(string ...$pieces): PromiseInterface
    {
        return self::events([
            ...array_map(fn (string $piece) => ['type' => 'text', 'text' => $piece], array_values($pieces)),
            ['type' => 'done'],
        ]);
    }

    /**
     * The model calls one function.
     *
     * @param  array<string, mixed>  $args
     */
    public static function call(string $name, array $args = [], string $id = 'call_1_1', string $text = ''): PromiseInterface
    {
        return self::calls([['id' => $id, 'name' => $name, 'args' => $args]], $text);
    }

    /**
     * The model calls several functions.
     *
     * @param  list<array{id: string, name: string, args?: array<string, mixed>}>  $calls
     */
    public static function calls(array $calls, string $text = ''): PromiseInterface
    {
        return self::events([
            ...($text === '' ? [] : [['type' => 'text', 'text' => $text]]),
            ['type' => 'tool_calls', 'calls' => array_map(fn (array $call) => ['args' => (object) ($call['args'] ?? [])] + $call, $calls)],
        ]);
    }

    /** An error before the answer: AIHelper's code with its status (429 `busy`, 401 `invalid_token`…). */
    public static function error(string $code, int $status, bool $retryable = false): PromiseInterface
    {
        return Http::response(['code' => $code, 'message' => $code, 'retryable' => $retryable], $status);
    }

    /** An answer that broke off: the text so far, then the `error` event. */
    public static function brokenOff(string $code, bool $retryable = false, string $text = ''): PromiseInterface
    {
        return self::events([
            ...($text === '' ? [] : [['type' => 'text', 'text' => $text]]),
            ['type' => 'error', 'code' => $code, 'message' => $code, 'retryable' => $retryable],
        ]);
    }

    /** @param  list<array<string, mixed>>  $events */
    public static function events(array $events): PromiseInterface
    {
        $lines = array_map(fn (array $event) => json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", $events);

        return Http::response(implode('', $lines), 200, self::HEADERS);
    }
}
