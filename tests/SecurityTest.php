<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Exceptions\AiHelperException;
use Foziluff\AiHelper\Facades\AiHelper;
use Foziluff\AiHelper\Services\AiHelperService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class SecurityTest extends TestCase
{
    private const string MESSAGE = 'Скидка для Ali Valiev, тел. 901234567';

    private const string ANSWER = 'The secret answer about Ali Valiev';

    public function test_the_log_holds_no_token_message_answer_or_user(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            self::error('failed', 502, true),
            self::events(['type' => 'text', 'text' => self::ANSWER], ['type' => 'tool_calls', 'calls' => [['id' => 'call_1_1', 'name' => 'lookup', 'args' => ['phone' => '901234567']]]]),
            self::text(self::ANSWER),
            self::error('busy', 429, true),
            self::error('invalid', 422),
            self::error('busy', 429, true),
        ])]);
        $user = ['id' => 'client-77', 'name' => 'Ali Valiev'];
        $tool = ['name' => 'lookup', 'description' => 'L.', 'parameters' => ['phone' => ['type' => 'string', 'description' => 'P.', 'max' => 20]]];

        $answer = AiHelper::ask(self::MESSAGE, $user, ['sender' => 'Ali Valiev Shop'], [$tool]);
        AiHelper::reply($answer, ['lookup' => ['passport' => 'AB1234567']]);
        foreach ([true, false] as $wait) {
            try {
                AiHelper::ask(self::MESSAGE, $user, conversation: $answer->conversation, wait: $wait);
            } catch (AiHelperException) {
            }
        }

        $log = $this->logged();
        $this->assertStringContainsString('AIHelper', $log);
        $this->assertStringContainsString($answer->conversation, $log);
        $this->assertStringContainsString('busy, waiting', $log);
        $this->assertStringContainsString('failed, retrying', $log);
        foreach ([self::TOKEN, 'Bearer', 'Скидка', '901234567', 'Ali', 'Valiev', 'client-77', 'secret answer', 'AB1234567'] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
    }

    public function test_the_token_goes_in_the_header_only(): void
    {
        Http::fake([self::CHAT => self::text('ok')]);

        AiHelper::ask('Hi', 'u1');

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
            && ! str_contains($request->url(), self::TOKEN)
            && ! str_contains($request->body(), self::TOKEN));
    }

    public function test_a_dump_of_the_service_shows_no_token(): void
    {
        foreach ([$this->app?->make(AiHelperService::class), AiHelper::withToken('aih_second_secret_token')] as $service) {
            ob_start();
            var_dump($service);
            $dump = print_r($service, true).ob_get_clean();

            $this->assertStringNotContainsString('aih_', $dump);
            $this->assertStringContainsString('ai.example.test', $dump);
        }
    }

    public function test_an_exception_message_holds_nothing_of_the_request(): void
    {
        Http::fake([self::CHAT => self::error('invalid', 422)]);

        try {
            AiHelper::ask(self::MESSAGE, 'u1');
            $this->fail('No exception');
        } catch (AiHelperException $e) {
            $this->assertSame('AIHelper rejected the request as invalid.', $e->getMessage());
        }
    }

    public function test_the_service_is_one_stateless_instance(): void
    {
        $this->assertSame($this->app?->make(AiHelperService::class), $this->app?->make(AiHelperService::class));
        $this->assertTrue((new \ReflectionClass(AiHelperService::class))->isReadOnly());
    }
}
