<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Exceptions\AiHelperNoPendingCallsException;
use Foziluff\AiHelper\Exceptions\AiHelperToolResultsMismatchException;
use Foziluff\AiHelper\Exceptions\ToolRefusedException;
use Foziluff\AiHelper\Facades\AiHelper;
use Foziluff\AiHelper\Support\AiAnswer;
use Foziluff\AiHelper\Support\AiToolCall;
use Foziluff\AiHelper\Support\Tool;
use Foziluff\AiHelper\Testing\FakeAnswer;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class ToolCallsTest extends TestCase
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

    public function test_a_verdict_comes_in_one_line(): void
    {
        Http::fake([self::CHAT => FakeAnswer::call('verdict', self::VERDICT)]);

        $verdict = AiHelper::ask('Скидка 20% до воскресенья!', ['id' => 'client-5', 'name' => 'Shop'], ['sender' => 'SHOP', 'recipients' => 1200, 'scheduled_at' => null], [Tool::fromFile($this->verdictFile())], wait: true)
            ->onlyCall('verdict');

        $this->assertInstanceOf(AiToolCall::class, $verdict);
        $this->assertSame('call_1_1', $verdict->id);
        $this->assertSame('approve', $verdict->arg('decision'));
        $this->assertNull($verdict->arg('translation'));
        $this->assertSame('-', $verdict->arg('client_message', '-'));
        $this->assertSame(self::VERDICT, $verdict->args);
        Http::assertSentCount(1);
    }

    public function test_anything_but_one_call_of_the_function_is_no_verdict(): void
    {
        $call = fn (string $name, string $id = 'call_1_1') => new AiToolCall($id, $name, []);

        $this->assertNull((new AiAnswer('c', 'u', 'I cannot check this.'))->onlyCall('verdict'));
        $this->assertNull((new AiAnswer('c', 'u', '', [$call('other')]))->onlyCall('verdict'));
        $this->assertNull((new AiAnswer('c', 'u', '', [$call('verdict'), $call('verdict', 'call_1_2')]))->onlyCall('verdict'));
        $this->assertSame('call_1_2', (new AiAnswer('c', 'u', '', [$call('other'), $call('verdict', 'call_1_2')]))->call('verdict')?->id);
        $this->assertNull((new AiAnswer('c', 'u', 'text'))->call('verdict'));
    }

    public function test_calls_come_with_the_text_before_them(): void
    {
        Http::fake([self::CHAT => FakeAnswer::calls([
            ['id' => 'call_1_1', 'name' => 'sales_report', 'args' => ['period' => '3']],
            ['id' => 'call_1_2', 'name' => 'debts', 'args' => []],
        ], 'Checking the report. ')]);

        $answer = AiHelper::ask('Sales?', 'u1', tools: [Tool::make('sales_report', 'S.'), Tool::make('debts', 'D.')]);

        $this->assertTrue($answer->hasCalls());
        $this->assertSame('Checking the report. ', $answer->text);
        $this->assertSame(['sales_report', 'debts'], array_map(fn (AiToolCall $call) => $call->name, $answer->calls));
        $this->assertSame([], $answer->calls[1]->args);
    }

    public function test_results_go_back_by_id_or_by_name(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            FakeAnswer::calls([
                ['id' => 'call_1_1', 'name' => 'sales_report', 'args' => ['period' => '3']],
                ['id' => 'call_1_2', 'name' => 'debts'],
            ]),
            FakeAnswer::text('37 sold, no debts.'),
        ])]);

        $answer = AiHelper::ask('Sales?', ['id' => 'u1', 'name' => 'Ali'], tools: [Tool::make('sales_report', 'S.'), Tool::make('debts', 'D.')]);
        $final = AiHelper::reply($answer, ['call_1_1' => ['sold' => 37], 'debts' => []]);

        $this->assertSame('37 sold, no debts.', $final->text);
        $this->assertSame($answer->conversation, $final->conversation);
        $this->assertSame([
            'conversation' => $answer->conversation,
            'user' => ['id' => 'u1'],
            'tool_results' => [['id' => 'call_1_1', 'result' => ['sold' => 37]], ['id' => 'call_1_2', 'result' => []]],
        ], $this->sentBodies()[1]);
    }

    public function test_results_that_do_not_match_the_calls_are_refused_before_sending(): void
    {
        Http::fake([self::CHAT => FakeAnswer::calls([
            ['id' => 'call_1_1', 'name' => 'report'],
            ['id' => 'call_1_2', 'name' => 'report'],
        ])]);
        $answer = AiHelper::ask('Two reports', 'u1', tools: [Tool::make('report', 'R.')]);

        foreach ([[], ['call_1_1' => 1], ['report' => 1, 'call_1_2' => 2], ['call_1_1' => 1, 'call_1_2' => 2, 'call_9_9' => 3]] as $results) {
            try {
                AiHelper::reply($answer, $results);
                $this->fail('No exception for '.json_encode($results));
            } catch (AiHelperToolResultsMismatchException) {
            }
        }
        Http::assertSentCount(1);
    }

    public function test_a_complete_answer_has_nothing_to_reply_to(): void
    {
        $this->expectException(AiHelperNoPendingCallsException::class);

        AiHelper::reply(new AiAnswer((string) Str::uuid(), 'u1', 'Done.'), ['x' => 1]);
    }

    public function test_functions_with_a_handler_are_run_here_and_the_answer_goes_on(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            FakeAnswer::call('sales_report', ['period' => '3', 'building_id' => null], text: 'Looking. '),
            FakeAnswer::text('37 apartments.'),
        ])]);
        $seen = [];
        $tool = Tool::make('sales_report', 'S.')
            ->enum('period', 'P.', ['3', '6'], required: true)
            ->integer('building_id', 'B.', 1, 99)
            ->using(function (array $args, AiToolCall $call) use (&$seen) {
                $seen[] = [$args, $call->id];

                return ['sold' => 37];
            });

        $answer = AiHelper::ask('Sales?', 'u1', tools: [$tool]);

        $this->assertSame('Looking. 37 apartments.', $answer->text);
        $this->assertFalse($answer->hasCalls());
        $this->assertSame([[['period' => '3', 'building_id' => null], 'call_1_1']], $seen);
        $this->assertSame([['id' => 'call_1_1', 'result' => ['sold' => 37]]], $this->sentBodies()[1]['tool_results']);
    }

    public function test_a_refusing_handler_tells_the_model_why(): void
    {
        Http::fake([self::CHAT => Http::sequence([FakeAnswer::call('salary'), FakeAnswer::text('Not available.')])]);
        $tool = Tool::make('salary', 'S.')->using(fn () => throw new ToolRefusedException('Not open to this user.'));

        AiHelper::ask('Salaries?', 'u1', tools: [$tool]);

        $this->assertSame([['id' => 'call_1_1', 'result' => ['error' => 'Not open to this user.']]], $this->sentBodies()[1]['tool_results']);
    }

    public function test_a_failing_handler_is_reported_and_the_model_gets_a_neutral_refusal(): void
    {
        Exceptions::fake();
        Http::fake([self::CHAT => Http::sequence([FakeAnswer::call('report'), FakeAnswer::text('Sorry.')])]);
        $tool = Tool::make('report', 'R.')->using(fn () => throw new RuntimeException('SQLSTATE secret details'));

        AiHelper::ask('Report?', 'u1', tools: [$tool]);

        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame([['id' => 'call_1_1', 'result' => ['error' => 'The function failed. Answer without its data.']]], $this->sentBodies()[1]['tool_results']);
    }

    public function test_calls_without_a_handler_come_back_and_reply_sends_the_handled_ones_too(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            FakeAnswer::calls([['id' => 'call_1_1', 'name' => 'auto'], ['id' => 'call_1_2', 'name' => 'manual', 'args' => ['x' => 1]]]),
            FakeAnswer::text('Both done.'),
        ])]);
        $tools = [Tool::make('auto', 'A.')->using(fn () => 'auto result'), Tool::make('manual', 'M.')];

        $answer = AiHelper::ask('Do both', 'u1', tools: $tools);

        $this->assertSame(['manual'], array_map(fn (AiToolCall $call) => $call->name, $answer->calls));
        $this->assertNull($answer->onlyCall('manual'));
        Http::assertSentCount(1);

        $final = AiHelper::reply($answer, ['manual' => 'manual result']);

        $this->assertSame('Both done.', $final->text);
        $this->assertSame([['id' => 'call_1_1', 'result' => 'auto result'], ['id' => 'call_1_2', 'result' => 'manual result']], $this->sentBodies()[1]['tool_results']);
    }

    public function test_handlers_of_later_turns_run_after_reply(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            FakeAnswer::call('manual'),
            FakeAnswer::call('auto', id: 'call_2_1'),
            FakeAnswer::text('Done.'),
        ])]);
        $answer = AiHelper::ask('Go', 'u1', tools: [Tool::make('manual', 'M.'), Tool::make('auto', 'A.')->using(fn () => 1)]);

        $final = AiHelper::reply($answer, ['manual' => 0]);

        $this->assertSame('Done.', $final->text);
        $this->assertSame([['id' => 'call_2_1', 'result' => 1]], $this->sentBodies()[2]['tool_results']);
    }

    public function test_handlers_stop_after_six_turns_and_the_last_calls_come_back(): void
    {
        Http::fake([self::CHAT => FakeAnswer::call('loop')]);
        $runs = 0;
        $tool = Tool::make('loop', 'L.')->using(function () use (&$runs) {
            return ++$runs;
        });

        $answer = AiHelper::ask('Loop', 'u1', tools: [$tool]);

        Http::assertSentCount(6);
        $this->assertSame(5, $runs);
        $this->assertSame('loop', $answer->onlyCall('loop')?->name);
    }

    public function test_broken_utf8_in_a_result_does_not_stop_the_answer(): void
    {
        Http::fake([self::CHAT => Http::sequence([FakeAnswer::call('report'), FakeAnswer::text('ok')])]);
        $tool = Tool::make('report', 'R.')->using(fn () => ['name' => "Ali\xB1"]);

        $this->assertSame('ok', AiHelper::ask('Report', 'u1', tools: [$tool])->text);
        $this->assertSame("Ali\u{FFFD}", data_get($this->sentBodies()[1], 'tool_results.0.result.name'));
    }
}
