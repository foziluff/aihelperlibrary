<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Exceptions\AiHelperNoPendingCallsException;
use Foziluff\AiHelper\Exceptions\AiHelperToolResultsMismatchException;
use Foziluff\AiHelper\Exceptions\AiHelperUnavailableException;
use Foziluff\AiHelper\Facades\AiHelper;
use Foziluff\AiHelper\Support\AiAnswer;
use Foziluff\AiHelper\Support\AiToolCall;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

class CallsTest extends TestCase
{
    /** @var array<string, mixed> */
    private const array VERDICT = [
        'decision' => 'approve',
        'risk' => 'low',
        'category' => 'ok',
        'language' => 'русский, кириллица',
        'translation' => null,
        'reason' => 'Обычная акция магазина.',
        'client_message' => null,
    ];

    public function test_a_single_call_comes_in_one_line(): void
    {
        Http::fake([self::CHAT => self::calls(['verdict', self::VERDICT])]);

        $verdict = AiHelper::ask('Скидка 20% до воскресенья!', ['id' => 'client-5', 'name' => 'Shop'], ['sender' => 'SHOP', 'recipients' => 1200], [$this->verdictFile()], wait: true)
            ->onlyCall('verdict');

        $this->assertInstanceOf(AiToolCall::class, $verdict);
        $this->assertSame('call_1_1', $verdict->id);
        $this->assertSame('verdict', $verdict->name);
        $this->assertSame(self::VERDICT, $verdict->args);
        $this->assertSame('approve', $verdict->arg('decision'));
        $this->assertNull($verdict->arg('translation'));
        $this->assertSame('-', $verdict->arg('client_message', '-'));
        $this->assertSame('-', $verdict->arg('not_declared', '-'));
        Http::assertSentCount(1);
    }

    public function test_a_call_without_arguments_has_none(): void
    {
        Http::fake([self::CHAT => self::calls(['now'])]);

        $this->assertSame([], AiHelper::ask('Time?', 'u1')->onlyCall('now')?->args);
    }

    /** @return array<string, array{list<array{string, string}>, string, bool, string|null}> */
    public static function answers(): array
    {
        return [
            'text only' => [[], 'verdict', false, null],
            'another function' => [[['call_1_1', 'other']], 'verdict', false, null],
            'the function twice' => [[['call_1_1', 'verdict'], ['call_1_2', 'verdict']], 'verdict', false, 'call_1_1'],
            'the function after another' => [[['call_1_1', 'other'], ['call_1_2', 'verdict']], 'verdict', false, 'call_1_2'],
            'exactly the function' => [[['call_1_1', 'verdict']], 'verdict', true, 'call_1_1'],
        ];
    }

    /** @param  list<array{string, string}>  $calls */
    #[DataProvider('answers')]
    public function test_only_call_is_exactly_one_call_of_the_function(array $calls, string $name, bool $only, ?string $first): void
    {
        $answer = new AiAnswer('c', 'u', 'Some text', array_map(fn (array $call) => new AiToolCall($call[0], $call[1]), $calls));

        $this->assertSame($only, $answer->onlyCall($name) !== null);
        $this->assertSame($first, $answer->call($name)?->id);
        $this->assertSame($calls !== [], $answer->hasCalls());
    }

    public function test_calls_come_with_the_text_before_them(): void
    {
        Http::fake([self::CHAT => self::events(
            ['type' => 'text', 'text' => 'Checking '],
            ['type' => 'text', 'text' => 'the report. '],
            ['type' => 'tool_calls', 'calls' => [
                ['id' => 'call_1_1', 'name' => 'sales_report', 'args' => ['period' => '3', 'building_id' => null]],
                ['id' => 'call_1_2', 'name' => 'debts', 'args' => (object) []],
            ]],
        )]);

        $answer = AiHelper::ask('Sales?', 'u1', tools: [['name' => 'sales_report', 'description' => 'S.'], ['name' => 'debts', 'description' => 'D.']]);

        $this->assertTrue($answer->hasCalls());
        $this->assertSame('Checking the report. ', $answer->text);
        $this->assertSame(['sales_report', 'debts'], array_map(fn (AiToolCall $call) => $call->name, $answer->calls));
        $this->assertSame(['period' => '3', 'building_id' => null], $answer->calls[0]->args);
        $this->assertNull($answer->calls[0]->arg('building_id'));
        $this->assertSame([], $answer->calls[1]->args);
    }

    public function test_results_go_back_by_id_or_by_name_in_the_order_of_the_calls(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            self::calls(['sales_report', ['period' => '3']], ['debts']),
            self::text('37 sold, no debts.'),
        ])]);

        $answer = AiHelper::ask('Sales?', ['id' => 'u1', 'name' => 'Ali'], tools: [['name' => 'sales_report', 'description' => 'S.'], ['name' => 'debts', 'description' => 'D.']]);
        $final = AiHelper::reply($answer, ['debts' => [], 'call_1_1' => ['sold' => 37]]);

        $this->assertSame('37 sold, no debts.', $final->text);
        $this->assertFalse($final->hasCalls());
        $this->assertSame($answer->conversation, $final->conversation);
        $this->assertSame('u1', $final->userId);
        $this->assertSame([
            'conversation' => $answer->conversation,
            'user' => ['id' => 'u1'],
            'tool_results' => [['id' => 'call_1_1', 'result' => ['sold' => 37]], ['id' => 'call_1_2', 'result' => []]],
        ], $this->sentBodies()[1]);
    }

    public function test_any_json_value_is_a_result(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            self::calls(['a'], ['b'], ['c'], ['d'], ['e']),
            self::text('ok'),
        ])]);
        $answer = AiHelper::ask('Go', 'u1');

        AiHelper::reply($answer, ['call_1_1' => null, 'call_1_2' => 42, 'call_1_3' => 'text', 'call_1_4' => [1, 2], 'call_1_5' => ['error' => 'Not open to this user.']]);

        $this->assertSame([null, 42, 'text', [1, 2], ['error' => 'Not open to this user.']], data_get($this->sentBodies()[1], 'tool_results.*.result'));
    }

    public function test_broken_utf8_and_nan_in_a_result_do_not_stop_the_answer(): void
    {
        Http::fake([self::CHAT => Http::sequence([self::calls(['report']), self::text('ok')])]);
        $answer = AiHelper::ask('Report', 'u1');

        $this->assertSame('ok', AiHelper::reply($answer, ['report' => ['name' => "Ali\xB1", 'share' => NAN]])->text);
        $this->assertSame(['name' => "Ali\u{FFFD}", 'share' => 0], data_get($this->sentBodies()[1], 'tool_results.0.result'));
    }

    public function test_a_conversation_goes_on_through_several_turns_of_calls(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            self::calls(['clients']),
            self::calls(['debts', ['client_id' => 5], 'call_2_1'], ['payments', ['client_id' => 5], 'call_2_2']),
            self::text('Client 5 owes 100.'),
            self::text('Yes, since May.'),
        ])]);

        $answer = AiHelper::ask('Who owes?', 'u1');
        $answer = AiHelper::reply($answer, ['clients' => [5]]);
        $this->assertSame(['call_2_1', 'call_2_2'], array_map(fn (AiToolCall $call) => $call->id, $answer->calls));
        $answer = AiHelper::reply($answer, ['debts' => 100, 'payments' => []]);
        $next = AiHelper::ask('Since when?', 'u1', conversation: $answer->conversation);

        $this->assertSame('Client 5 owes 100.', $answer->text);
        $this->assertSame('Yes, since May.', $next->text);
        $bodies = $this->sentBodies();
        $this->assertCount(4, $bodies);
        $this->assertSame(array_fill(0, 4, $answer->conversation), array_column($bodies, 'conversation'));
        $this->assertSame([['id' => 'call_2_1', 'result' => 100], ['id' => 'call_2_2', 'result' => []]], $bodies[2]['tool_results']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function mismatched(): array
    {
        return [
            'none' => [[]],
            'one of two' => [['call_1_1' => 1]],
            'a name of two calls' => [['report' => 1, 'call_1_2' => 2, 'single' => 3]],
            'an unknown id' => [['call_1_1' => 1, 'call_1_2' => 2, 'call_9_9' => 3]],
            'an unknown name' => [['call_1_1' => 1, 'call_1_2' => 2, 'other' => 3]],
            'the same call twice' => [['call_1_1' => 1, 'call_1_2' => 2, 'single' => 3, 'call_1_3' => 4]],
        ];
    }

    /** @param  array<string, mixed>  $results */
    #[DataProvider('mismatched')]
    public function test_results_that_do_not_match_the_calls_are_refused_before_sending(array $results): void
    {
        Http::fake();
        $answer = new AiAnswer((string) Str::uuid(), 'u1', '', [new AiToolCall('call_1_1', 'report'), new AiToolCall('call_1_2', 'report'), new AiToolCall('call_1_3', 'single')]);
        $this->expectException(AiHelperToolResultsMismatchException::class);

        try {
            AiHelper::reply($answer, $results);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_a_complete_answer_has_nothing_to_reply_to(): void
    {
        Http::fake();
        $this->expectException(AiHelperNoPendingCallsException::class);

        try {
            AiHelper::reply(new AiAnswer((string) Str::uuid(), 'u1', 'Done.'), ['x' => 1]);
        } finally {
            Http::assertNothingSent();
        }
    }

    /** @return array<string, array{string}> */
    public static function undocumentedCalls(): array
    {
        $calls = fn (mixed $calls) => json_encode(['type' => 'tool_calls', 'calls' => $calls])."\n";

        return [
            'calls missing' => [json_encode(['type' => 'tool_calls'])."\n"],
            'calls not a list' => [$calls(['x' => 1])],
            'no calls' => [$calls([])],
            'nine calls' => [$calls(array_fill(0, 9, ['id' => 'c', 'name' => 'a', 'args' => ['x' => 1]]))],
            'a call not an object' => [$calls(['verdict'])],
            'a call without id' => [$calls([['name' => 'a', 'args' => ['x' => 1]]])],
            'an empty id' => [$calls([['id' => '', 'name' => 'a']])],
            'a call without name' => [$calls([['id' => 'c', 'args' => ['x' => 1]]])],
            'args a list' => [$calls([['id' => 'c', 'name' => 'a', 'args' => [1, 2]]])],
            'args a string' => [$calls([['id' => 'c', 'name' => 'a', 'args' => 'x']])],
        ];
    }

    #[DataProvider('undocumentedCalls')]
    public function test_undocumented_calls_are_never_returned(string $body): void
    {
        Http::fake([self::CHAT => Http::response($body, 200)]);
        $this->expectException(AiHelperUnavailableException::class);

        try {
            AiHelper::ask('Hi', 'u1');
        } finally {
            // A question is asked again: nothing of it was kept.
            Http::assertSentCount(3);
        }
    }

    public function test_the_readme_chat_loop_runs_until_the_answer(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            self::calls(['sales_report', ['period' => '3']], ['debts', ['client_id' => 5]]),
            self::calls(['sales_report', ['period' => '6'], 'call_2_1']),
            self::text('Done.'),
        ])]);

        $answer = AiHelper::ask('Sales and debts?', user: 'u1', tools: [$this->verdictFile()]);
        while ($answer->hasCalls()) {
            $results = [];
            foreach ($answer->calls as $call) {
                $results[$call->id] = match ($call->name) {
                    'sales_report' => ['sold' => $call->arg('period') === '3' ? 37 : 70],
                    default => ['error' => 'Not open to this user.'],
                };
            }
            $answer = AiHelper::reply($answer, $results);
        }

        $this->assertSame('Done.', $answer->text);
        $bodies = $this->sentBodies();
        $this->assertSame([['id' => 'call_1_1', 'result' => ['sold' => 37]], ['id' => 'call_1_2', 'result' => ['error' => 'Not open to this user.']]], $bodies[1]['tool_results']);
        $this->assertSame([['id' => 'call_2_1', 'result' => ['sold' => 70]]], $bodies[2]['tool_results']);
    }

    public function test_the_readme_fake_works(): void
    {
        Http::fake([
            '*/api/v1/chat' => Http::response(json_encode([
                'type' => 'tool_calls',
                'calls' => [['id' => 'call_1_1', 'name' => 'verdict', 'args' => ['decision' => 'approve', 'risk' => 'low', 'category' => 'ok']]],
            ])."\n"),
        ]);

        $verdict = AiHelper::ask('20% off until Sunday!', user: 'client-1', tools: [$this->verdictFile()])->onlyCall('verdict');

        $this->assertSame('approve', $verdict?->arg('decision'));
    }
}
