<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Exceptions\AiHelperNotConfiguredException;
use Foziluff\AiHelper\Facades\AiHelper;
use Foziluff\AiHelper\Services\AiHelperService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class ProjectsTest extends TestCase
{
    private const string CHAT_TOKEN = 'aih_chat_9876543210zyxwvutsrqponmlkjihgfedcbaZYXWVU';

    public function test_another_project_is_asked_with_its_own_token(): void
    {
        Http::fake([self::CHAT => self::text('ok')]);

        AiHelper::withToken(self::CHAT_TOKEN)->ask('Hi', 'u1');
        AiHelper::ask('Hi', 'u1');

        $tokens = Http::recorded()->map(fn (array $pair) => $pair[0]->header('Authorization')[0] ?? null)->all();
        $this->assertSame(['Bearer '.self::CHAT_TOKEN, 'Bearer '.self::TOKEN], $tokens);
    }

    public function test_another_project_replies_with_its_own_token(): void
    {
        Http::fake([self::CHAT => Http::sequence([self::calls(['report']), self::text('done')])]);
        $chat = AiHelper::withToken(self::CHAT_TOKEN);

        $answer = $chat->ask('Report', 'u1');
        $chat->reply($answer, ['report' => 1]);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => isset($request['tool_results']) && $request->hasHeader('Authorization', 'Bearer '.self::CHAT_TOKEN));
    }

    public function test_with_token_keeps_the_url_and_leaves_the_default_untouched(): void
    {
        $default = $this->app?->make(AiHelperService::class);
        $chat = AiHelper::withToken(self::CHAT_TOKEN);

        $this->assertNotSame($default, $chat);
        $this->assertSame('ai.example.test', $chat->host());
        $this->assertSame($default, $this->app?->make(AiHelperService::class));
        $this->assertNotSame($chat, AiHelper::withToken(self::CHAT_TOKEN));
    }

    public function test_a_token_from_config_that_is_not_set_sends_nothing(): void
    {
        Http::fake();
        $chat = AiHelper::withToken(null);

        $this->assertFalse($chat->configured());
        $this->expectException(AiHelperNotConfiguredException::class);

        try {
            $chat->ask('Hi', 'u1');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_the_default_project_is_read_from_config(): void
    {
        Http::fake([self::CHAT => self::text('ok')]);
        $this->app?->forgetInstance(AiHelperService::class);
        AiHelper::clearResolvedInstances();
        $this->app?->make('config')->set('aihelper.token', self::CHAT_TOKEN);

        AiHelper::ask('Hi', 'u1');

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.self::CHAT_TOKEN));
    }
}
