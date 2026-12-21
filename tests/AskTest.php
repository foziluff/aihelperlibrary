<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Exceptions\AiHelperInvalidRequestException;
use Foziluff\AiHelper\Exceptions\AiHelperNotConfiguredException;
use Foziluff\AiHelper\Exceptions\AiHelperRequestTooLargeException;
use Foziluff\AiHelper\Facades\AiHelper;
use Foziluff\AiHelper\Services\AiHelperService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

class AskTest extends TestCase
{
    public function test_a_question_sends_the_documented_request(): void
    {
        Http::fake([self::CHAT => self::text('Hello')]);
        $inline = ['name' => 'now', 'description' => 'The current time.'];

        AiHelper::ask('How many sales?', ['id' => 42, 'name' => 'Ali', 'role' => 'manager'], ['page' => '/sales', 'count' => 3, 'beta' => true, 'empty' => null], [$this->verdictFile(), $inline], labels: ['all.settings' => 'Settings']);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::CHAT
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer '.self::TOKEN)
            && $request->hasHeader('Content-Type', 'application/json')
            && $request->hasHeader('Accept', 'application/x-ndjson, application/json')
            && $request->hasHeader('Accept-Language', 'en'));

        $body = $this->sentBodies()[0];
        $this->assertTrue(Str::isUuid($body['conversation']));
        $this->assertSame([
            'conversation' => $body['conversation'],
            'message' => 'How many sales?',
            'user' => ['id' => '42', 'name' => 'Ali', 'role' => 'manager'],
            'context' => ['page' => '/sales', 'count' => 3, 'beta' => true, 'empty' => null],
            'labels' => ['all.settings' => 'Settings'],
            'tools' => [json_decode((string) file_get_contents($this->verdictFile()), true), $inline],
        ], $body);
    }

    public function test_empty_fields_are_left_out_and_a_bare_id_is_the_user(): void
    {
        Http::fake([self::CHAT => self::text('Hi')]);

        AiHelper::ask('Hi', 7);
        AiHelper::ask('Hi', 'client-7', [], [], labels: []);

        [$first, $second] = $this->sentBodies();
        $this->assertSame(['conversation', 'message', 'user'], array_keys($first));
        $this->assertSame(['id' => '7'], $first['user']);
        $this->assertSame(['conversation', 'message', 'user'], array_keys($second));
        $this->assertSame(['id' => 'client-7'], $second['user']);
    }

    public function test_tools_may_be_any_iterable(): void
    {
        Http::fake([self::CHAT => self::text('Hi')]);

        AiHelper::ask('Hi', 'u1', tools: (function () {
            yield ['name' => 'a', 'description' => 'A.'];
            yield ['name' => 'b', 'description' => 'B.'];
        })());

        $this->assertSame(['a', 'b'], data_get($this->sentBodies()[0], 'tools.*.name'));
    }

    public function test_every_question_gets_a_new_conversation_unless_one_is_given(): void
    {
        Http::fake([self::CHAT => self::text('Hi')]);
        $conversation = (string) Str::uuid();

        $first = AiHelper::ask('Hi', 'u1');
        $second = AiHelper::ask('Hi', 'u1');
        $third = AiHelper::ask('And?', 'u1', conversation: $conversation);

        $this->assertNotSame($first->conversation, $second->conversation);
        $this->assertSame($conversation, $third->conversation);
        $bodies = $this->sentBodies();
        $this->assertSame($first->conversation, $bodies[0]['conversation']);
        $this->assertSame($conversation, $bodies[2]['conversation']);
    }

    public function test_the_text_comes_whole(): void
    {
        Http::fake([self::CHAT => self::text('Продано ', '12 ', 'квартир 🏠.')]);

        $answer = AiHelper::ask('Сколько?', 'u1');

        $this->assertSame('Продано 12 квартир 🏠.', $answer->text);
        $this->assertSame('Продано 12 квартир 🏠.', (string) $answer);
        $this->assertFalse($answer->hasCalls());
        $this->assertSame([], $answer->calls);
        $this->assertSame('u1', $answer->userId);
    }

    public function test_a_done_without_text_is_an_empty_answer(): void
    {
        Http::fake([self::CHAT => self::events(['type' => 'done'])]);

        $this->assertSame('', AiHelper::ask('Hi', 'u1')->text);
    }

    public function test_unknown_events_and_foreign_lines_are_skipped(): void
    {
        Http::fake([self::CHAT => Http::response(implode("\n", [
            '{"type":"text","text":"A"}',
            '',
            '{"type":"usage","tokens":5}',
            'not json',
            '[1,2]',
            '"a string"',
            '{"text":"no type"}',
            '{"type":"text","text":5}',
            '{"type":"text"}',
            "{\"type\":\"text\",\"text\":\"B\"}\r",
            '{"type":"done"}',
        ]), 200)]);

        $this->assertSame('AB', AiHelper::ask('Hi', 'u1')->text);
    }

    public function test_the_last_event_may_have_no_newline_and_nothing_after_it_counts(): void
    {
        Http::fake([self::CHAT => Http::response("{\"type\":\"text\",\"text\":\"A\"}\n{\"type\":\"done\"}\n{\"type\":\"text\",\"text\":\"late\"}", 200)]);

        $this->assertSame('A', AiHelper::ask('Hi', 'u1')->text);
    }

    /** @return array<string, array{string}> */
    public static function badMessages(): array
    {
        return [
            'empty' => [''],
            'blank' => ["  \n\t "],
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
            $this->assertSame(['message' => ['The message must be 1-4000 characters.']], $e->errors);
            $this->assertFalse($e->retryable());
        }
        Http::assertNothingSent();
    }

    public function test_a_message_of_4000_characters_is_sent_as_is(): void
    {
        Http::fake([self::CHAT => self::text('ok')]);
        $message = " \n".str_repeat('я', 3_996)." \n";

        AiHelper::ask($message, 'u1');

        $this->assertSame($message, $this->sentBodies()[0]['message']);
    }

    /** @return array<string, array{mixed}> */
    public static function badUsers(): array
    {
        return [
            'email' => ['ali@example.com'],
            'empty' => [''],
            'too long' => [str_repeat('a', 65)],
            'no id' => [['name' => 'Ali']],
            'null id' => [['id' => null]],
            'float id' => [['id' => 1.5]],
            'bool id' => [['id' => true]],
            'phone with spaces' => ['+992 90 123 45 67'],
            'cyrillic' => ['клиент'],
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

    public function test_a_user_id_of_64_allowed_characters_is_sent(): void
    {
        Http::fake([self::CHAT => self::text('ok')]);
        $id = 'client:42.a_b-'.str_repeat('x', 50);

        AiHelper::ask('Hi', $id);

        $this->assertSame($id, data_get($this->sentBodies()[0], 'user.id'));
    }

    /** @return array<string, array{string}> */
    public static function badConversations(): array
    {
        return ['a name' => ['chat-1'], 'empty' => [''], 'a uuid with junk' => ['3f1c2b8e-4d1a-4c3b-9a2e-1f0d3c5b7a90x']];
    }

    #[DataProvider('badConversations')]
    public function test_a_conversation_must_be_a_uuid(string $conversation): void
    {
        Http::fake();
        $this->expectException(InvalidArgumentException::class);

        try {
            AiHelper::ask('Hi', 'u1', conversation: $conversation);
        } finally {
            Http::assertNothingSent();
        }
    }

    /** @return array<string, array{string}> */
    public static function badToolFiles(): array
    {
        return [
            'missing' => ['missing.json'],
            'a directory' => [''],
            'broken json' => ['broken.json'],
            'a list' => ['list.json'],
        ];
    }

    #[DataProvider('badToolFiles')]
    public function test_a_tool_file_that_is_not_one_json_object_is_refused(string $file): void
    {
        Http::fake();
        $dir = sys_get_temp_dir().'/aihelper-'.Str::random(8);
        mkdir($dir);
        file_put_contents("$dir/broken.json", '{"name": "t",');
        file_put_contents("$dir/list.json", '[{"name": "t"}]');
        $this->expectException(InvalidArgumentException::class);

        try {
            AiHelper::ask('Hi', 'u1', tools: [$file === '' ? $dir : "$dir/$file"]);
        } finally {
            Http::assertNothingSent();
            array_map('unlink', glob("$dir/*") ?: []);
            rmdir($dir);
        }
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
            'blank token' => [self::URL, '   '],
            'no url' => [null, self::TOKEN],
            'empty url' => ['', self::TOKEN],
            'plain http to another host' => ['http://ai.example.test', self::TOKEN],
            'plain http to a private address' => ['http://192.168.1.10:8011', self::TOKEN],
            'another scheme' => ['ftp://ai.example.test', self::TOKEN],
            'credentials in the url' => ['https://user:pass@ai.example.test', self::TOKEN],
            'a query in the url' => ['https://ai.example.test/?x=1', self::TOKEN],
            'a fragment in the url' => ['https://ai.example.test/#x', self::TOKEN],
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
        Http::fake(['http://127.0.0.1:8011/api/v1/chat' => self::text('local')]);
        $this->app?->instance(AiHelperService::class, new AiHelperService('http://127.0.0.1:8011', self::TOKEN));

        $this->assertTrue(AiHelper::configured());
        $this->assertSame('local', AiHelper::ask('Hi', 'u1')->text);
        $this->assertTrue((new AiHelperService('http://localhost', self::TOKEN))->configured());
        $this->assertTrue((new AiHelperService('http://LOCALHOST:8011', self::TOKEN))->configured());
        $this->assertTrue((new AiHelperService('http://[::1]:8011', self::TOKEN))->configured());
        $this->assertTrue((new AiHelperService('HTTPS://ai.example.test', self::TOKEN))->configured());
    }

    public function test_a_service_under_a_path_is_reached_by_its_path(): void
    {
        Http::fake(['https://example.test/aihelper/api/v1/chat' => self::text('ok')]);
        $this->app?->instance(AiHelperService::class, new AiHelperService('https://example.test/aihelper/', self::TOKEN));

        $this->assertSame('ok', AiHelper::ask('Hi', 'u1')->text);
    }

    public function test_the_default_url_is_aihelper_anzob_com(): void
    {
        /** @var array{url: string, token: string|null} $config */
        $config = require __DIR__.'/../config/aihelper.php';

        $this->assertSame('https://aihelper.anzob.com', $config['url']);
        $this->assertSame('aihelper.anzob.com', (new AiHelperService($config['url'], self::TOKEN))->host());
    }

    public function test_the_host_is_shown_without_the_token(): void
    {
        $this->assertSame('ai.example.test', AiHelper::host());
        $this->assertSame('', (new AiHelperService(null, self::TOKEN))->host());
        $this->assertTrue(AiHelper::configured());
    }
}
