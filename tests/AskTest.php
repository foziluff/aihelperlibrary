<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Exceptions\AiHelperInvalidRequestException;
use Foziluff\AiHelper\Exceptions\AiHelperNotConfiguredException;
use Foziluff\AiHelper\Exceptions\AiHelperRequestTooLargeException;
use Foziluff\AiHelper\Facades\AiHelper;
use Foziluff\AiHelper\Services\AiHelperService;
use Foziluff\AiHelper\Support\Tool;
use Foziluff\AiHelper\Testing\FakeAnswer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class AskTest extends TestCase
{
    public function test_a_question_sends_the_documented_request(): void
    {
        Http::fake([self::CHAT => FakeAnswer::text('Hello')]);

        AiHelper::ask('How many sales?', ['id' => 42, 'name' => 'Ali'], ['page' => '/sales', 'count' => 3], [Tool::fromFile($this->verdictFile())], labels: ['all.settings' => 'Settings']);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $verdict = json_decode((string) file_get_contents($this->verdictFile()), true);

            return $request->url() === self::CHAT
                && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->hasHeader('Accept-Language', 'en')
                && Str::isUuid($request['conversation'])
                && $request['message'] === 'How many sales?'
                && $request['user'] === ['id' => '42', 'name' => 'Ali']
                && $request['context'] === ['page' => '/sales', 'count' => 3]
                && $request['labels'] === ['all.settings' => 'Settings']
                && $request['tools'] == [$verdict]
                && ! isset($request['tool_results']);
        });
    }

    public function test_empty_fields_are_left_out_and_a_bare_id_is_the_user(): void
    {
        Http::fake([self::CHAT => FakeAnswer::text('Hi')]);

        AiHelper::ask('Hi', 7);

        $body = $this->sentBodies()[0];
        $this->assertSame(['conversation', 'message', 'user'], array_keys($body));
        $this->assertSame(['id' => '7'], $body['user']);
    }

    public function test_every_question_gets_a_new_conversation_unless_one_is_given(): void
    {
        Http::fake([self::CHAT => FakeAnswer::text('Hi')]);
        $conversation = (string) Str::uuid();

        $first = AiHelper::ask('Hi', 'u1');
        $second = AiHelper::ask('Hi', 'u1');
        $third = AiHelper::ask('And?', 'u1', conversation: $conversation);

        $this->assertNotSame($first->conversation, $second->conversation);
        $this->assertSame($conversation, $third->conversation);
        $this->assertSame($conversation, $this->sentBodies()[2]['conversation']);
    }

    public function test_the_text_comes_whole(): void
    {
        Http::fake([self::CHAT => FakeAnswer::text('Sold ', '12 ', 'apartments.')]);

        $answer = AiHelper::ask('How many?', 'u1');

        $this->assertSame('Sold 12 apartments.', $answer->text);
        $this->assertSame('Sold 12 apartments.', (string) $answer);
        $this->assertFalse($answer->hasCalls());
        $this->assertSame('u1', $answer->userId);
    }

    public function test_the_text_is_streamed_piece_by_piece(): void
    {
        Http::fake([self::CHAT => FakeAnswer::text('One ', 'two ', 'three')]);
        $pieces = [];

        $answer = AiHelper::ask('Count', 'u1', onText: function (string $piece) use (&$pieces) {
            $pieces[] = $piece;
        });

        $this->assertSame(['One ', 'two ', 'three'], $pieces);
        $this->assertSame('One two three', $answer->text);
    }

    public function test_unknown_events_and_blank_lines_are_skipped(): void
    {
        Http::fake([self::CHAT => Http::response("{\"type\":\"text\",\"text\":\"A\"}\n\n{\"type\":\"usage\",\"tokens\":5}\nnot json\n{\"type\":\"text\",\"text\":\"B\"}\n{\"type\":\"done\"}", 200)]);

        $this->assertSame('AB', AiHelper::ask('Hi', 'u1')->text);
    }

    public function test_the_last_event_may_have_no_newline(): void
    {
        Http::fake([self::CHAT => Http::response("{\"type\":\"text\",\"text\":\"A\"}\n{\"type\":\"done\"}", 200)]);

        $this->assertSame('A', AiHelper::ask('Hi', 'u1')->text);
    }

    /** @return array<string, array{string}> */
    public static function badMessages(): array
    {
        return [
            'empty' => [''],
            'blank' => ["  \n "],
            'too long' => [str_repeat('я', 4_001)],
        ];
    }

    #[DataProvider('badMessages')]
    public function test_a_message_out_of_bounds_is_refused_before_any_request(string $message): void
    {
        Http::fake();

        try {
            AiHelper::ask($message, 'u1');
            $this->fail('No exception');
        } catch (AiHelperInvalidRequestException $e) {
            $this->assertArrayHasKey('message', $e->errors);
        }
        Http::assertNothingSent();
    }

    public function test_a_message_of_4000_characters_is_sent(): void
    {
        Http::fake([self::CHAT => FakeAnswer::text('ok')]);

        AiHelper::ask(str_repeat('я', 4_000), 'u1');

        Http::assertSentCount(1);
    }

    /** @return array<string, array{mixed}> */
    public static function badUsers(): array
    {
        return [
            'email' => ['ali@example.com'],
            'empty' => [''],
            'too long' => [str_repeat('a', 65)],
            'no id' => [['name' => 'Ali']],
            'phone with spaces' => ['+992 90 123 45 67'],
        ];
    }

    #[DataProvider('badUsers')]
    public function test_a_user_id_that_is_not_an_internal_id_is_refused(mixed $user): void
    {
        Http::fake();
        $this->expectException(InvalidArgumentException::class);

        try {
            /** @phpstan-ignore argument.type */
            AiHelper::ask('Hi', $user);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_conversation_must_be_a_uuid(): void
    {
        Http::fake();
        $this->expectException(InvalidArgumentException::class);

        AiHelper::ask('Hi', 'u1', conversation: 'chat-1');
    }

    public function test_tools_named_twice_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AiHelper::ask('Hi', 'u1', tools: [Tool::make('a', 'A.'), ['name' => 'a', 'description' => 'A again.']]);
    }

    public function test_a_body_over_one_megabyte_is_not_sent(): void
    {
        Http::fake();
        $this->expectException(AiHelperRequestTooLargeException::class);

        try {
            AiHelper::ask('Hi', 'u1', ['menu' => str_repeat('x', 1_048_576)]);
        } finally {
            Http::assertNothingSent();
        }
    }

    /** @return array<string, array{string|null, string|null}> */
    public static function notConfigured(): array
    {
        return [
            'no token' => [self::URL, null],
            'empty token' => [self::URL, ''],
            'no url' => [null, self::TOKEN],
            'plain http to another host' => ['http://ai.example.test', self::TOKEN],
            'credentials in the url' => ['https://user:pass@ai.example.test', self::TOKEN],
            'a query in the url' => ['https://ai.example.test/?x=1', self::TOKEN],
            'not a url' => ['ai.example.test', self::TOKEN],
        ];
    }

    #[DataProvider('notConfigured')]
    public function test_nothing_is_sent_when_not_configured(?string $url, ?string $token): void
    {
        Http::fake();
        $this->app?->instance(AiHelperService::class, new AiHelperService($url, $token));
        $this->assertFalse(AiHelper::configured());
        $this->expectException(AiHelperNotConfiguredException::class);

        try {
            AiHelper::ask('Hi', 'u1');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_plain_http_is_allowed_to_this_machine_only(): void
    {
        Http::fake(['http://127.0.0.1:8011/api/v1/chat' => FakeAnswer::text('local')]);
        $this->app?->instance(AiHelperService::class, new AiHelperService('http://127.0.0.1:8011', self::TOKEN));

        $this->assertTrue(AiHelper::configured());
        $this->assertSame('local', AiHelper::ask('Hi', 'u1')->text);
        $this->assertTrue((new AiHelperService('http://localhost', self::TOKEN))->configured());
        $this->assertTrue((new AiHelperService('http://[::1]:8011', self::TOKEN))->configured());
    }

    public function test_a_service_under_a_path_is_reached_by_its_path(): void
    {
        Http::fake(['https://example.test/aihelper/api/v1/chat' => FakeAnswer::text('ok')]);
        $this->app?->instance(AiHelperService::class, new AiHelperService('https://example.test/aihelper/', self::TOKEN));

        $this->assertSame('ok', AiHelper::ask('Hi', 'u1')->text);
    }

    public function test_the_host_is_shown_without_the_token(): void
    {
        $this->assertSame('ai.example.test', AiHelper::host());
        $this->assertTrue(AiHelper::configured());
    }
}
