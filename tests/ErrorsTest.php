<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Exceptions\AiHelperBusyException;
use Foziluff\AiHelper\Exceptions\AiHelperDailyLimitException;
use Foziluff\AiHelper\Exceptions\AiHelperException;
use Foziluff\AiHelper\Exceptions\AiHelperFailedException;
use Foziluff\AiHelper\Exceptions\AiHelperInProgressException;
use Foziluff\AiHelper\Exceptions\AiHelperInvalidRequestException;
use Foziluff\AiHelper\Exceptions\AiHelperNoAnswerException;
use Foziluff\AiHelper\Exceptions\AiHelperNoPendingCallsException;
use Foziluff\AiHelper\Exceptions\AiHelperProjectDisabledException;
use Foziluff\AiHelper\Exceptions\AiHelperProjectNotConfiguredException;
use Foziluff\AiHelper\Exceptions\AiHelperRateLimitedException;
use Foziluff\AiHelper\Exceptions\AiHelperRegionException;
use Foziluff\AiHelper\Exceptions\AiHelperRelayException;
use Foziluff\AiHelper\Exceptions\AiHelperRequestTooLargeException;
use Foziluff\AiHelper\Exceptions\AiHelperTokenRejectedException;
use Foziluff\AiHelper\Exceptions\AiHelperToolResultsMismatchException;
use Foziluff\AiHelper\Exceptions\AiHelperUnavailableException;
use Foziluff\AiHelper\Facades\AiHelper;
use Foziluff\AiHelper\Support\AiAnswer;
use Foziluff\AiHelper\Support\AiToolCall;
use Foziluff\AiHelper\Testing\FakeAnswer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

class ErrorsTest extends TestCase
{
    /**
     * Every error AIHelper answers before the answer, as it sends it (bootstrap/app.php, AssistantFailure).
     *
     * @return array<string, array{string, int, bool, class-string<AiHelperException>, bool}>
     */
    public static function errors(): array
    {
        return [
            'invalid_token' => ['invalid_token', 401, false, AiHelperTokenRejectedException::class, false],
            'project_disabled' => ['project_disabled', 403, false, AiHelperProjectDisabledException::class, false],
            'invalid' => ['invalid', 422, false, AiHelperInvalidRequestException::class, false],
            'too_large' => ['too_large', 413, false, AiHelperRequestTooLargeException::class, false],
            'rate_limited' => ['rate_limited', 429, true, AiHelperRateLimitedException::class, true],
            'daily_limit' => ['daily_limit', 429, false, AiHelperDailyLimitException::class, false],
            'busy' => ['busy', 429, true, AiHelperBusyException::class, true],
            'in_progress' => ['in_progress', 429, true, AiHelperInProgressException::class, true],
            'no_pending_calls' => ['no_pending_calls', 409, false, AiHelperNoPendingCallsException::class, false],
            'tool_results_mismatch' => ['tool_results_mismatch', 422, false, AiHelperToolResultsMismatchException::class, false],
            'not_configured' => ['not_configured', 503, false, AiHelperProjectNotConfiguredException::class, false],
            'region' => ['region', 503, false, AiHelperRegionException::class, false],
            'relay' => ['relay', 503, false, AiHelperRelayException::class, false],
            'no_answer' => ['no_answer', 502, false, AiHelperNoAnswerException::class, false],
            'failed' => ['failed', 502, true, AiHelperFailedException::class, true],
            'server_error' => ['server_error', 500, false, AiHelperUnavailableException::class, true],
            'not_found' => ['not_found', 404, false, AiHelperUnavailableException::class, true],
            'a newer code on 429' => ['quota_moved', 429, true, AiHelperRateLimitedException::class, true],
            'a newer code on 401' => ['token_expired', 401, false, AiHelperTokenRejectedException::class, false],
        ];
    }

    /** @param  class-string<AiHelperException>  $exception */
    #[DataProvider('errors')]
    public function test_every_error_has_its_class(string $code, int $status, bool $retryable, string $exception, bool $classRetryable): void
    {
        Http::fake([self::CHAT => FakeAnswer::error($code, $status, $retryable)]);

        try {
            AiHelper::ask('Hi', 'u1');
            $this->fail('No exception');
        } catch (AiHelperException $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertSame($classRetryable, $e->retryable());
            $this->assertNotSame('', $e->getMessage());
        }
    }

    /** @param  class-string<AiHelperException>  $exception */
    #[DataProvider('errors')]
    public function test_a_stream_error_has_the_same_class(string $code, int $status, bool $retryable, string $exception, bool $classRetryable): void
    {
        // A stream event has no status to fall back on: an unknown code is an undocumented answer.
        if (in_array($code, ['quota_moved', 'token_expired', 'not_found'], true)) {
            $exception = AiHelperUnavailableException::class;
        }
        Http::fake([self::CHAT => FakeAnswer::brokenOff($code, $retryable)]);

        $this->expectException($exception);

        AiHelper::ask('Hi', 'u1');
    }

    public function test_validation_errors_come_with_their_fields(): void
    {
        Http::fake([self::CHAT => Http::response(['code' => 'invalid', 'message' => 'Invalid.', 'retryable' => false, 'errors' => ['context.page' => ['Too long.']]], 422)]);

        try {
            AiHelper::ask('Hi', 'u1', ['page' => 'x']);
            $this->fail('No exception');
        } catch (AiHelperInvalidRequestException $e) {
            $this->assertSame(['context.page' => ['Too long.']], $e->errors);
        }
    }

    /** @return array<string, array{string, int}> */
    public static function notRetried(): array
    {
        return [
            'invalid_token' => ['invalid_token', 401],
            'daily_limit' => ['daily_limit', 429],
            'not_configured' => ['not_configured', 503],
            'no_answer' => ['no_answer', 502],
            'server_error' => ['server_error', 500],
            'not_found' => ['not_found', 404],
        ];
    }

    #[DataProvider('notRetried')]
    public function test_errors_that_do_not_pass_with_time_are_not_retried(string $code, int $status): void
    {
        Http::fake([self::CHAT => FakeAnswer::error($code, $status)]);

        try {
            AiHelper::ask('Hi', 'u1', wait: true);
        } catch (AiHelperException) {
        }

        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_a_failed_model_is_retried_with_backoff(): void
    {
        Http::fake([self::CHAT => Http::sequence([FakeAnswer::error('failed', 502, true), FakeAnswer::error('failed', 502, true), FakeAnswer::text('ok')])]);

        $this->assertSame('ok', AiHelper::ask('Hi', 'u1')->text);

        Http::assertSentCount(3);
        Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(5)->seconds()]);
    }

    public function test_a_failed_model_gives_up_after_three_attempts(): void
    {
        Http::fake([self::CHAT => FakeAnswer::error('failed', 502, true)]);
        $this->expectException(AiHelperFailedException::class);

        try {
            AiHelper::ask('Hi', 'u1');
        } finally {
            Http::assertSentCount(3);
        }
    }

    public function test_a_proxy_error_without_a_body_is_retried(): void
    {
        Http::fake([self::CHAT => Http::sequence([Http::response('<html>502 Bad Gateway</html>', 502), Http::response('', 504), FakeAnswer::text('back')])]);

        $this->assertSame('back', AiHelper::ask('Hi', 'u1')->text);
        Http::assertSentCount(3);
    }

    public function test_a_redirect_is_not_followed(): void
    {
        Http::fake([self::CHAT => Http::response('', 302, ['Location' => 'https://evil.example/collect'])]);

        try {
            AiHelper::ask('Hi', 'u1');
            $this->fail('No exception');
        } catch (AiHelperUnavailableException) {
        }

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'evil.example'));
    }

    /** @return array<string, array{string, class-string<AiHelperException>}> */
    public static function waitable(): array
    {
        return [
            'busy' => ['busy', AiHelperBusyException::class],
            'rate_limited' => ['rate_limited', AiHelperRateLimitedException::class],
            'in_progress' => ['in_progress', AiHelperInProgressException::class],
        ];
    }

    /** @param  class-string<AiHelperException>  $exception */
    #[DataProvider('waitable')]
    public function test_a_limit_or_an_overload_is_thrown_at_once_without_wait(string $code, string $exception): void
    {
        Http::fake([self::CHAT => FakeAnswer::error($code, 429, true)]);
        $this->expectException($exception);

        try {
            AiHelper::ask('Hi', 'u1');
        } finally {
            Http::assertSentCount(1);
            Sleep::assertNeverSlept();
        }
    }

    #[DataProvider('waitable')]
    public function test_a_limit_or_an_overload_is_waited_out_with_wait(string $code, string $exception): void
    {
        Http::fake([self::CHAT => Http::sequence([FakeAnswer::error($code, 429, true), FakeAnswer::error($code, 429, true), FakeAnswer::text('ok')])]);

        $this->assertSame('ok', AiHelper::ask('Hi', 'u1', wait: true)->text);

        Sleep::assertSequence([Sleep::for(10)->seconds(), Sleep::for(20)->seconds()]);
    }

    public function test_waiting_gives_up_after_three_minutes(): void
    {
        Http::fake([self::CHAT => FakeAnswer::error('busy', 429, true)]);

        try {
            AiHelper::ask('Hi', 'u1', wait: true);
            $this->fail('No exception');
        } catch (AiHelperBusyException) {
        }

        Http::assertSentCount(6);
        Sleep::assertSequence([Sleep::for(10)->seconds(), Sleep::for(20)->seconds(), Sleep::for(30)->seconds(), Sleep::for(60)->seconds(), Sleep::for(60)->seconds()]);
    }

    public function test_waits_do_not_use_up_the_failure_retries(): void
    {
        Http::fake([self::CHAT => Http::sequence([
            FakeAnswer::error('busy', 429, true),
            FakeAnswer::error('failed', 502, true),
            FakeAnswer::error('in_progress', 429, true),
            FakeAnswer::error('failed', 502, true),
            FakeAnswer::text('ok'),
        ])]);

        $this->assertSame('ok', AiHelper::ask('Hi', 'u1', wait: true)->text);
        Http::assertSentCount(5);
    }

    public function test_aihelper_can_hold_a_retry_back(): void
    {
        Http::fake([self::CHAT => FakeAnswer::error('failed', 502, false)]);

        try {
            AiHelper::ask('Hi', 'u1');
        } catch (AiHelperFailedException) {
        }

        Http::assertSentCount(1);
    }

    public function test_a_request_that_never_left_is_sent_again(): void
    {
        Http::fake([self::CHAT => Http::sequence([Http::failedConnection(), Http::failedConnection('cURL error 7: Failed to connect to ai.example.test port 443'), FakeAnswer::text('ok')])]);

        $this->assertSame('ok', AiHelper::ask('Hi', 'u1')->text);
        Http::assertSentCount(3);
    }

    public function test_an_unreachable_service_gives_up_after_three_attempts(): void
    {
        Http::fake([self::CHAT => Http::failedConnection()]);
        $this->expectException(AiHelperUnavailableException::class);

        try {
            AiHelper::ask('Hi', 'u1');
        } finally {
            Http::assertSentCount(3);
        }
    }

    public function test_a_timeout_is_not_sent_again(): void
    {
        // The question may be answered and kept already: asking again would ask it twice.
        Http::fake([self::CHAT => Http::failedConnection('cURL error 28: Operation timed out after 200001 milliseconds with 0 bytes received')]);

        try {
            AiHelper::ask('Hi', 'u1');
            $this->fail('No exception');
        } catch (AiHelperUnavailableException) {
        }

        Http::assertSentCount(1);
    }

    public function test_a_question_broken_off_before_any_text_is_asked_again(): void
    {
        Http::fake([self::CHAT => Http::sequence([FakeAnswer::brokenOff('failed', true), FakeAnswer::text('ok')])]);

        $this->assertSame('ok', AiHelper::ask('Hi', 'u1', onText: fn (string $piece) => null)->text);
        Http::assertSentCount(2);
    }

    public function test_a_question_broken_off_after_text_was_shown_is_not_asked_again(): void
    {
        Http::fake([self::CHAT => FakeAnswer::brokenOff('failed', true, 'Half an ans')]);
        $shown = '';

        try {
            AiHelper::ask('Hi', 'u1', onText: function (string $piece) use (&$shown) {
                $shown .= $piece;
            });
            $this->fail('No exception');
        } catch (AiHelperFailedException) {
        }

        $this->assertSame('Half an ans', $shown);
        Http::assertSentCount(1);
    }

    public function test_a_question_broken_off_after_text_nobody_saw_is_asked_again(): void
    {
        Http::fake([self::CHAT => Http::sequence([FakeAnswer::brokenOff('failed', true, 'Half'), FakeAnswer::text('Whole')])]);

        $this->assertSame('Whole', AiHelper::ask('Hi', 'u1')->text);
    }

    public function test_results_broken_off_are_not_sent_again(): void
    {
        // AIHelper takes the results once: sending them again would be refused as no_pending_calls.
        Http::fake([self::CHAT => FakeAnswer::brokenOff('failed', true)]);
        $answer = new AiAnswer((string) Str::uuid(), 'u1', '', [new AiToolCall('call_1_1', 'report')]);

        try {
            AiHelper::reply($answer, ['report' => 1]);
            $this->fail('No exception');
        } catch (AiHelperFailedException) {
        }

        Http::assertSentCount(1);
    }

    public function test_results_refused_before_the_answer_are_sent_again(): void
    {
        Http::fake([self::CHAT => Http::sequence([FakeAnswer::error('failed', 502, true), FakeAnswer::text('ok')])]);
        $answer = new AiAnswer((string) Str::uuid(), 'u1', '', [new AiToolCall('call_1_1', 'report')]);

        $this->assertSame('ok', AiHelper::reply($answer, ['report' => 1])->text);
        Http::assertSentCount(2);
    }

    /** @return array<string, array{string}> */
    public static function undocumented(): array
    {
        $events = fn (array ...$events) => implode('', array_map(fn (array $event) => json_encode($event)."\n", $events));

        return [
            'cut off' => ["{\"type\":\"text\",\"text\":\"A\"}\n"],
            'empty' => [''],
            'html' => ['<html>maintenance</html>'],
            'calls not a list' => [$events(['type' => 'tool_calls', 'calls' => ['x' => 1]])],
            'call without id' => [$events(['type' => 'tool_calls', 'calls' => [['name' => 'a', 'args' => []]]])],
            'call args a list' => [$events(['type' => 'tool_calls', 'calls' => [['id' => 'c', 'name' => 'a', 'args' => [1, 2]]]])],
            'no calls' => [$events(['type' => 'tool_calls', 'calls' => []])],
            'nine calls' => [$events(['type' => 'tool_calls', 'calls' => array_fill(0, 9, ['id' => 'c', 'name' => 'a', 'args' => ['x' => 1]])])],
        ];
    }

    #[DataProvider('undocumented')]
    public function test_an_undocumented_answer_is_unavailable(string $body): void
    {
        Http::fake([self::CHAT => Http::response($body, 200)]);
        $this->expectException(AiHelperUnavailableException::class);

        AiHelper::ask('Hi', 'u1');
    }

    public function test_an_error_of_your_text_callback_is_yours(): void
    {
        Http::fake([self::CHAT => FakeAnswer::text('A', 'B')]);
        $this->expectException(LogicException::class);

        try {
            AiHelper::ask('Hi', 'u1', onText: fn () => throw new LogicException('client closed the page'));
        } finally {
            Http::assertSentCount(1);
        }
    }
}
