<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\AiHelperServiceProvider;
use Foziluff\AiHelper\Facades\AiHelper;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const string URL = 'https://ai.example.test';

    protected const string TOKEN = 'aih_test_0123456789abcdefghijklmnopqrstuvwxyzABCDEF';

    protected const string CHAT = self::URL.'/api/v1/chat';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Sleep::fake();
    }

    protected function getPackageProviders($app): array
    {
        return [AiHelperServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['AiHelper' => AiHelper::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('aihelper.url', self::URL);
        $app['config']->set('aihelper.token', self::TOKEN);
        $app['config']->set('logging.default', 'test');
        $app['config']->set('logging.channels.test', ['driver' => 'monolog', 'handler' => TestHandler::class]);
    }

    /**
     * The JSON bodies of the requests sent, in order.
     *
     * @return list<array<string, mixed>>
     */
    protected function sentBodies(): array
    {
        $bodies = [];
        foreach (Http::recorded() as [$request]) {
            $body = json_decode($request->body(), true);
            $bodies[] = is_array($body) ? $body : [];
        }

        /** @var list<array<string, mixed>> $bodies */
        return $bodies;
    }

    /** Everything written to the log, as one string. */
    protected function logged(): string
    {
        $logger = Log::channel('test');
        $monolog = $logger instanceof Logger ? $logger->getLogger() : null;
        $handler = $monolog instanceof Monolog ? $monolog->getHandlers()[0] ?? null : null;

        return $handler instanceof TestHandler ? (string) json_encode(array_map(fn (LogRecord $record) => $record->toArray(), $handler->getRecords())) : '';
    }

    /**
     * An NDJSON answer of AIHelper: one event per line.
     *
     * @param  array<string, mixed>  ...$events
     */
    protected static function events(array ...$events): PromiseInterface
    {
        return Http::response(implode('', array_map(fn (array $event) => json_encode($event, JSON_UNESCAPED_UNICODE)."\n", $events)), 200, ['Content-Type' => 'application/x-ndjson']);
    }

    /** A text answer, in pieces. */
    protected static function text(string ...$pieces): PromiseInterface
    {
        return self::events(...[...array_map(fn (string $piece) => ['type' => 'text', 'text' => $piece], array_values($pieces)), ['type' => 'done']]);
    }

    /**
     * The model calls functions: `[name, args, id]` each.
     *
     * @param  array{0: string, 1?: array<string, mixed>, 2?: string}  ...$calls
     */
    protected static function calls(array ...$calls): PromiseInterface
    {
        return self::events(['type' => 'tool_calls', 'calls' => array_map(fn (array $call, int $n) => [
            'id' => $call[2] ?? 'call_1_'.($n + 1),
            'name' => $call[0],
            'args' => (object) ($call[1] ?? []),
        ], array_values($calls), array_keys(array_values($calls)))]);
    }

    /** An error before the answer, as AIHelper sends it. */
    protected static function error(string $code, int $status, bool $retryable = false): PromiseInterface
    {
        return Http::response(['code' => $code, 'message' => 'Localized text', 'retryable' => $retryable], $status);
    }

    /** An answer broken off by an `error` event, after some text. */
    protected static function brokenOff(string $code, bool $retryable, string $text = ''): PromiseInterface
    {
        return self::events(...[...($text === '' ? [] : [['type' => 'text', 'text' => $text]]), ['type' => 'error', 'code' => $code, 'message' => 'Localized text', 'retryable' => $retryable]]);
    }

    protected function verdictFile(): string
    {
        return __DIR__.'/fixtures/verdict-tool.json';
    }
}
