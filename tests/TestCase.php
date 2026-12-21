<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\AiHelperServiceProvider;
use Foziluff\AiHelper\Facades\AiHelper;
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

    protected function verdictFile(): string
    {
        return __DIR__.'/fixtures/verdict-tool.json';
    }
}
