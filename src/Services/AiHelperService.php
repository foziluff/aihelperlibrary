<?php

namespace Foziluff\AiHelper\Services;

use Closure;
use Foziluff\AiHelper\Exceptions\AiHelperBusyException;
use Foziluff\AiHelper\Exceptions\AiHelperDailyLimitException;
use Foziluff\AiHelper\Exceptions\AiHelperException;
use Foziluff\AiHelper\Exceptions\AiHelperFailedException;
use Foziluff\AiHelper\Exceptions\AiHelperInProgressException;
use Foziluff\AiHelper\Exceptions\AiHelperInvalidRequestException;
use Foziluff\AiHelper\Exceptions\AiHelperNoAnswerException;
use Foziluff\AiHelper\Exceptions\AiHelperNoPendingCallsException;
use Foziluff\AiHelper\Exceptions\AiHelperNotConfiguredException;
use Foziluff\AiHelper\Exceptions\AiHelperProjectDisabledException;
use Foziluff\AiHelper\Exceptions\AiHelperProjectNotConfiguredException;
use Foziluff\AiHelper\Exceptions\AiHelperRateLimitedException;
use Foziluff\AiHelper\Exceptions\AiHelperRegionException;
use Foziluff\AiHelper\Exceptions\AiHelperRelayException;
use Foziluff\AiHelper\Exceptions\AiHelperRequestTooLargeException;
use Foziluff\AiHelper\Exceptions\AiHelperTokenRejectedException;
use Foziluff\AiHelper\Exceptions\AiHelperToolResultsMismatchException;
use Foziluff\AiHelper\Exceptions\AiHelperUnavailableException;
use Foziluff\AiHelper\Exceptions\ToolRefusedException;
use Foziluff\AiHelper\Support\AiAnswer;
use Foziluff\AiHelper\Support\AiToolCall;
use Foziluff\AiHelper\Support\Limits;
use Foziluff\AiHelper\Support\TextCallback;
use Foziluff\AiHelper\Support\Tool;
use Generator;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as Status;
use Throwable;

/**
 * AIHelper: `POST /api/v1/chat` by the project's token, the answer read as NDJSON (`text` pieces, then
 * `done`, `tool_calls` or `error`). AIHelper keeps the conversation by its UUID; functions are declared
 * in the request and run here, their results go back as `tool_results`.
 *
 * Retries: an answer that never started (a limit, an overload, a failure of the model, AIHelper down) is
 * asked again, since AIHelper neither keeps nor counts what it did not answer. A broken answer is asked
 * again only for a question whose text has not been shown yet: function results are taken once.
 * The log never holds the token, the message, the answer or the user.
 */
readonly class AiHelperService
{
    private const string PATH = 'api/v1/chat';

    /** Requests per turn while the model fails or AIHelper is down: the first and 2 retries. */
    private const int ATTEMPTS = 3;

    /** Seconds before each retry. */
    private const array BACKOFF = [2, 5];

    /** Seconds of each wait for a limit, an overload or the user's previous answer (with `wait`): 3 minutes in all. */
    private const array WAITS = [10, 20, 30, 60, 60];

    /** Requests of one ask() or reply() at most: AIHelper lets the model call functions in 5 turns, the 6th answers. */
    private const int MAX_TURNS = 6;

    /** Seconds to connect, and for the whole answer: AIHelper stops asking the model after 150 seconds. */
    private const int CONNECT_TIMEOUT = 10;

    private const int TIMEOUT = 200;

    /** Bytes read from a stream at a time, and of one event at most. */
    private const int CHUNK = 8_192;

    private const int MAX_EVENT = 4_194_304;

    /** Guzzle 7 also calls these a connection failure, though the request was sent. */
    private const string SENT_FAILURES = '/Operation timed out|Empty reply from server/i';

    /** Hosts an http URL may point to: the token never crosses a network in clear text. */
    private const array LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];

    private const string EVENT_TEXT = 'text';

    private const string EVENT_TOOL_CALLS = 'tool_calls';

    private const string EVENT_DONE = 'done';

    private const string EVENT_ERROR = 'error';

    /** What the model gets when a handler failed unexpectedly (the exception is reported, not shown). */
    private const string TOOL_FAILED = 'The function failed. Answer without its data.';

    private const int JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private const string LOG = '[AI] AIHelper';

    public function __construct(
        private ?string $url,
        #[\SensitiveParameter] private ?string $token,
    ) {}

    /** Whether the token is set and the URL is https (http only for this machine). */
    public function configured(): bool
    {
        return filled($this->token) && $this->safeUrl();
    }

    /** The AIHelper host, safe to show an administrator (never the token). */
    public function host(): string
    {
        $host = is_string($this->url) ? parse_url($this->url, PHP_URL_HOST) : null;

        return is_string($host) ? $host : '';
    }

    /**
     * A question. The answer comes whole: its text and the calls of functions without a handler; functions
     * with a handler (Tool::using) are run here and the conversation goes on by itself.
     *
     * @param  string|int|array<string, scalar|null>  $user  the asking user: an internal id, or `['id' => …, 'name' => …]` with any fields the prompt uses
     * @param  array<string, scalar|null>  $context  values of the prompt (`{{context.page}}`); the text to check goes in `$message`, never here
     * @param  iterable<Tool|array<array-key, mixed>>  $tools  functions the model may call: Tool or a declaration as AIHelper takes it
     * @param  string|null  $conversation  the UUID of a conversation to go on; null starts a new one
     * @param  array<string, string|null>  $labels  labels of your interface in the user's language (`{{label.all.settings}}`)
     * @param  bool  $wait  wait out limits and overloads, up to 3 minutes (queues, cron); a page had better get the error at once
     * @param  (Closure(string): void)|null  $onText  each piece of the text as it comes, to stream it on
     *
     * @throws AiHelperException any failure, by its class
     * @throws InvalidArgumentException a mistake in the call: the user id, the conversation, the tools
     */
    public function ask(
        string $message,
        string|int|array $user,
        array $context = [],
        iterable $tools = [],
        ?string $conversation = null,
        array $labels = [],
        bool $wait = false,
        ?Closure $onText = null,
    ): AiAnswer {
        $this->assertConfigured();
        $conversation ??= (string) Str::uuid();
        if (! Str::isUuid($conversation)) {
            throw new InvalidArgumentException('The conversation must be a UUID.');
        }
        $user = $this->user($user);
        $tools = $this->tools($tools);
        if (! Limits::fitsMessage($message)) {
            throw new AiHelperInvalidRequestException(['message' => ['The message must be 1-'.Limits::MAX_MESSAGE.' characters.']]);
        }

        $body = array_filter([
            'conversation' => $conversation,
            'message' => $message,
            'user' => $user,
            'context' => $context,
            'labels' => $labels,
            'tools' => array_map(fn (Tool $tool) => $tool->toArray(), $tools),
        ], fn (mixed $value) => $value !== []);

        return $this->converse($body, $conversation, $user['id'], $tools, $wait, $onText);
    }

    /**
     * The results of the calls the model waits for, and its next answer.
     *
     * @param  array<string, mixed>  $results  by call id, or by function name when the answer has one call of it;
     *                                         any JSON value, `['error' => '…']` tells the model why there is none
     *
     * @throws AiHelperException any failure, by its class
     */
    public function reply(AiAnswer $answer, array $results, bool $wait = false, ?Closure $onText = null): AiAnswer
    {
        $this->assertConfigured();
        if (! $answer->hasCalls()) {
            throw new AiHelperNoPendingCallsException;
        }

        $waiting = [];
        foreach ($answer->calls as $call) {
            $waiting[$call->id] = $call->name;
        }
        $given = [];
        foreach ($results as $key => $result) {
            $id = isset($waiting[$key]) ? (string) $key : $this->callOf($waiting, (string) $key);
            if ($id === null || array_key_exists($id, $given)) {
                throw new AiHelperToolResultsMismatchException;
            }
            $given[$id] = $result;
        }
        if (count($given) !== count($waiting)) {
            throw new AiHelperToolResultsMismatchException;
        }

        return $this->converse($this->results($answer->conversation, $answer->userId, $answer->handled() + $given), $answer->conversation, $answer->userId, $answer->tools(), $wait, $onText);
    }

    /**
     * Turns of the conversation until the model answers or waits for a function without a handler.
     *
     * @param  array<string, mixed>  $body
     * @param  list<Tool>  $tools
     */
    private function converse(array $body, string $conversation, string $userId, array $tools, bool $wait, ?Closure $onText): AiAnswer
    {
        $handlers = [];
        foreach ($tools as $tool) {
            if ($tool->handler !== null) {
                $handlers[$tool->name] = $tool->handler;
            }
        }

        $text = '';
        for ($turn = 1; ; $turn++) {
            ['text' => $piece, 'calls' => $calls] = $this->send($body, $conversation, $wait, $onText);
            $text .= $piece;

            $handled = [];
            $waiting = [];
            foreach ($calls as $call) {
                if (isset($handlers[$call->name]) && $turn < self::MAX_TURNS) {
                    $handled[$call->id] = $this->run($handlers[$call->name], $call);
                } else {
                    $waiting[] = $call;
                }
            }
            if ($calls === [] || $waiting !== []) {
                return new AiAnswer($conversation, $userId, $text, $waiting, $handled, $tools);
            }

            $body = $this->results($conversation, $userId, $handled);
        }
    }

    /**
     * One turn: the request, with its retries.
     *
     * @param  array<string, mixed>  $body
     * @return array{text: string, calls: list<AiToolCall>}
     */
    private function send(array $body, string $conversation, bool $wait, ?Closure $onText): array
    {
        $payload = json_encode($body, self::JSON);
        if ($payload === false) {
            throw new InvalidArgumentException('The request cannot be encoded as JSON: '.json_last_error_msg());
        }
        if (strlen($payload) > Limits::MAX_BODY) {
            throw new AiHelperRequestTooLargeException;
        }
        $question = isset($body['message']);

        $attempt = 0;
        $waits = 0;
        while (true) {
            $attempt++;
            $started = hrtime(true);
            $emit = $onText === null ? null : new TextCallback($onText);

            $outcome = $this->attempt($payload, $emit);
            if ($emit?->error !== null) {
                throw $emit->error;
            }
            if (isset($outcome['turn'])) {
                Log::info(self::LOG.' answered', ['conversation' => $conversation, 'attempt' => $attempt, 'calls' => count($outcome['turn']['calls']), 'ms' => intdiv(hrtime(true) - $started, 1_000_000)]);

                return $outcome['turn'];
            }

            ['failure' => $failure, 'retryable' => $retryable, 'status' => $status, 'answered' => $answered] = $outcome;
            // A broken answer may already be kept by AIHelper: only a question with nothing shown is asked again.
            $again = $retryable && (! $answered || ($question && $emit?->called !== true));
            $context = ['conversation' => $conversation, 'status' => $status, 'reason' => class_basename($failure), 'attempt' => $attempt];

            if ($again && $this->waitable($failure)) {
                if ($wait && $waits < count(self::WAITS)) {
                    $seconds = self::WAITS[$waits++];
                    Log::info(self::LOG.' busy, waiting', $context + ['seconds' => $seconds]);
                    Sleep::for($seconds)->seconds();
                    $attempt--;

                    continue;
                }
            } elseif ($again && $attempt < self::ATTEMPTS) {
                Log::warning(self::LOG.' failed, retrying', $context);
                Sleep::for(self::BACKOFF[$attempt - 1])->seconds();

                continue;
            }

            Log::warning(self::LOG.' gave no answer', $context);
            throw $failure;
        }
    }

    /**
     * One request and its answer, or why there is none.
     *
     * @return array{turn: array{text: string, calls: list<AiToolCall>}}|array{failure: AiHelperException, retryable: bool, status: int|null, answered: bool}
     */
    private function attempt(string $payload, ?TextCallback $emit): array
    {
        $deadline = hrtime(true) + self::TIMEOUT * 1_000_000_000;
        try {
            $response = $this->client($emit !== null)->withBody($payload, 'application/json')->post(self::PATH);
        } catch (ConnectionException $e) {
            // Sent again only when it never left: a timed out question may be answered and kept already.
            return ['failure' => new AiHelperUnavailableException, 'retryable' => $this->notSent($e), 'status' => null, 'answered' => false];
        }

        $status = $response->status();
        if ($status !== Status::HTTP_OK) {
            $error = $response->json();
            $error = is_array($error) ? $error : [];
            $failure = $this->failure($error['code'] ?? null, $status, $error['errors'] ?? null);

            // AIHelper's own `retryable` can only hold a retry back. Without one (nginx, a proxy) a 5xx is
            // an outage worth another try, a redirect or a 4xx is not.
            $flag = $error['retryable'] ?? ($status >= Status::HTTP_INTERNAL_SERVER_ERROR || $status === Status::HTTP_TOO_MANY_REQUESTS);

            return ['failure' => $failure, 'retryable' => $failure->retryable() && $flag !== false, 'status' => $status, 'answered' => false];
        }

        try {
            return $this->events($this->chunks($response, $emit !== null, $deadline), $emit);
        } catch (Throwable) {
            // Cut off, undocumented or broken while read (a reset). Past the deadline it is not asked again:
            // AIHelper itself gives up long before.
            return ['failure' => new AiHelperUnavailableException, 'retryable' => hrtime(true) < $deadline, 'status' => $status, 'answered' => true];
        }
    }

    /**
     * The events of the answer, line by line: the text, then the last event.
     *
     * @param  iterable<string>  $chunks
     * @return array{turn: array{text: string, calls: list<AiToolCall>}}|array{failure: AiHelperException, retryable: bool, status: int, answered: bool}
     *
     * @throws AiHelperUnavailableException the answer broke off or is not the documented one
     */
    private function events(iterable $chunks, ?TextCallback $emit): array
    {
        $text = '';
        $buffer = '';
        foreach ($chunks as $chunk) {
            $buffer .= $chunk;
            while (($end = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $end);
                $buffer = substr($buffer, $end + 1);
                $last = $this->event($line, $text, $emit);
                if ($last !== null) {
                    return $last;
                }
            }
            if (strlen($buffer) > self::MAX_EVENT) {
                throw new AiHelperUnavailableException;
            }
        }
        $last = $this->event($buffer, $text, $emit);

        // No last event: the stream was cut off.
        return $last ?? throw new AiHelperUnavailableException;
    }

    /**
     * One event: a piece of text is added (null is returned), the last event ends the answer.
     *
     * @return array{turn: array{text: string, calls: list<AiToolCall>}}|array{failure: AiHelperException, retryable: bool, status: int, answered: bool}|null
     */
    private function event(string $line, string &$text, ?TextCallback $emit): ?array
    {
        $event = json_decode($line, true);
        if (! is_array($event)) {
            return null;
        }

        switch ($event['type'] ?? null) {
            case self::EVENT_TEXT:
                $piece = $event['text'] ?? null;
                if (is_string($piece) && $piece !== '') {
                    $text .= $piece;
                    if ($emit !== null) {
                        $emit($piece);
                    }
                }

                return null;
            case self::EVENT_DONE:
                return ['turn' => ['text' => $text, 'calls' => []]];
            case self::EVENT_TOOL_CALLS:
                return ['turn' => ['text' => $text, 'calls' => $this->calls($event['calls'] ?? null)]];
            case self::EVENT_ERROR:
                $failure = $this->failure($event['code'] ?? null, null, null);

                return ['failure' => $failure, 'retryable' => $failure->retryable() && ($event['retryable'] ?? true) !== false, 'status' => Status::HTTP_OK, 'answered' => true];
            default:
                // An event of a newer AIHelper: skipped.
                return null;
        }
    }

    /**
     * The pieces of the body: as they come when the text is streamed on, else the whole body at once.
     *
     * @return Generator<int, string>
     */
    private function chunks(Response $response, bool $streamed, int $deadline): Generator
    {
        if (! $streamed) {
            yield $response->body();

            return;
        }

        $body = $response->toPsrResponse()->getBody();
        while (! $body->eof()) {
            if (hrtime(true) > $deadline) {
                throw new AiHelperUnavailableException;
            }
            $chunk = $body->read(self::CHUNK);
            if ($chunk === '' && $body->getMetadata('timed_out') === true) {
                throw new AiHelperUnavailableException;
            }
            yield $chunk;
        }
    }

    /**
     * The calls of a `tool_calls` event.
     *
     * @return list<AiToolCall>
     *
     * @throws AiHelperUnavailableException not the documented event
     */
    private function calls(mixed $calls): array
    {
        if (! is_array($calls) || ! array_is_list($calls) || $calls === [] || count($calls) > Limits::MAX_CALLS) {
            throw new AiHelperUnavailableException;
        }

        $parsed = [];
        foreach ($calls as $call) {
            $id = is_array($call) ? $call['id'] ?? null : null;
            $name = is_array($call) ? $call['name'] ?? null : null;
            $args = is_array($call) ? $call['args'] ?? [] : null;
            if (! is_string($id) || $id === '' || ! is_string($name) || ! is_array($args) || ($args !== [] && array_is_list($args))) {
                throw new AiHelperUnavailableException;
            }
            /** @var array<string, mixed> $args */
            $parsed[] = new AiToolCall($id, $name, $args);
        }

        return $parsed;
    }

    /** The reason of an error by its code, or by the status when the code is unknown (a newer AIHelper, a proxy). */
    private function failure(mixed $code, ?int $status, mixed $errors): AiHelperException
    {
        return match ($code) {
            'invalid_token' => new AiHelperTokenRejectedException,
            'project_disabled' => new AiHelperProjectDisabledException,
            'invalid' => new AiHelperInvalidRequestException($this->errors($errors)),
            'too_large' => new AiHelperRequestTooLargeException,
            'rate_limited' => new AiHelperRateLimitedException,
            'daily_limit' => new AiHelperDailyLimitException,
            'busy' => new AiHelperBusyException,
            'in_progress' => new AiHelperInProgressException,
            'no_pending_calls' => new AiHelperNoPendingCallsException,
            'tool_results_mismatch' => new AiHelperToolResultsMismatchException,
            'not_configured' => new AiHelperProjectNotConfiguredException,
            'region' => new AiHelperRegionException,
            'relay' => new AiHelperRelayException,
            'no_answer' => new AiHelperNoAnswerException,
            'failed' => new AiHelperFailedException,
            default => match ($status) {
                Status::HTTP_UNAUTHORIZED => new AiHelperTokenRejectedException,
                Status::HTTP_FORBIDDEN => new AiHelperProjectDisabledException,
                Status::HTTP_REQUEST_ENTITY_TOO_LARGE => new AiHelperRequestTooLargeException,
                Status::HTTP_UNPROCESSABLE_ENTITY => new AiHelperInvalidRequestException($this->errors($errors)),
                Status::HTTP_TOO_MANY_REQUESTS => new AiHelperRateLimitedException,
                default => new AiHelperUnavailableException,
            },
        };
    }

    /** Waited for with `wait`, never retried at once: it passes with time, not with another try. */
    private function waitable(AiHelperException $failure): bool
    {
        return $failure instanceof AiHelperRateLimitedException || $failure instanceof AiHelperBusyException || $failure instanceof AiHelperInProgressException;
    }

    /**
     * Validation errors as AIHelper sent them: fields and their messages.
     *
     * @return array<string, list<string>>
     */
    private function errors(mixed $errors): array
    {
        $clean = [];
        foreach (is_array($errors) ? $errors : [] as $field => $messages) {
            $clean[(string) $field] = array_values(array_filter(is_array($messages) ? $messages : [], is_string(...)));
        }

        return $clean;
    }

    /** Whether the request never reached AIHelper: the host could not be resolved or connected to. */
    private function notSent(ConnectionException $e): bool
    {
        $previous = $e->getPrevious();

        return $previous instanceof ConnectException && preg_match(self::SENT_FAILURES, $previous->getMessage()) !== 1;
    }

    /**
     * The request carrying the results of a turn's calls.
     *
     * @param  array<string, mixed>  $results  by call id
     * @return array<string, mixed>
     */
    private function results(string $conversation, string $userId, array $results): array
    {
        return [
            'conversation' => $conversation,
            'user' => ['id' => $userId],
            'tool_results' => array_map(fn (string $id, mixed $result) => ['id' => $id, 'result' => $result], array_keys($results), array_values($results)),
        ];
    }

    /**
     * The result of a call by its handler: what it returns, or why there is none.
     *
     * @param  Closure(array<string, mixed>, AiToolCall): mixed  $handler
     */
    private function run(Closure $handler, AiToolCall $call): mixed
    {
        try {
            return $handler($call->args, $call);
        } catch (ToolRefusedException $e) {
            return ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            Exceptions::report($e);

            return ['error' => self::TOOL_FAILED];
        }
    }

    /**
     * The id of the only waiting call of the function.
     *
     * @param  array<string, string>  $waiting  names by call id
     */
    private function callOf(array $waiting, string $name): ?string
    {
        $ids = array_keys($waiting, $name, true);

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * @param  string|int|array<string, scalar|null>  $user
     * @return array{id: string}&array<string, scalar|null>
     */
    private function user(string|int|array $user): array
    {
        $user = is_array($user) ? $user : ['id' => $user];
        $id = $user['id'] ?? null;
        if ((! is_string($id) && ! is_int($id)) || preg_match(Limits::USER_ID, (string) $id) !== 1) {
            throw new InvalidArgumentException("The user id must be 1-64 latin letters, digits, '.', '_', ':' or '-': an internal id, never an email or a phone.");
        }

        return ['id' => (string) $id] + $user;
    }

    /**
     * @param  iterable<Tool|array<array-key, mixed>>  $tools
     * @return list<Tool>
     */
    private function tools(iterable $tools): array
    {
        $list = [];
        foreach ($tools as $tool) {
            $tool = Tool::from($tool);
            if (isset($list[$tool->name])) {
                throw new InvalidArgumentException("Tool `$tool->name` is given twice.");
            }
            $list[$tool->name] = $tool;
        }
        if (count($list) > Limits::MAX_TOOLS) {
            throw new InvalidArgumentException('At most '.Limits::MAX_TOOLS.' tools per question.');
        }

        return array_values($list);
    }

    private function assertConfigured(): void
    {
        if (! $this->configured()) {
            throw new AiHelperNotConfiguredException;
        }
    }

    private function safeUrl(): bool
    {
        $parts = is_string($this->url) ? parse_url($this->url) : false;
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);

        return $scheme === 'https' || ($scheme === 'http' && in_array(strtolower(trim($parts['host'], '[]')), self::LOCAL_HOSTS, true));
    }

    private function client(bool $streamed): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->url, '/'))
            ->withToken((string) $this->token)
            ->accept('application/x-ndjson, application/json')
            // AIHelper's messages are not used: the exception class is the reason.
            ->withHeaders(['Accept-Language' => 'en'])
            // A redirect would turn the POST into a GET or carry the token to another host.
            ->withoutRedirecting()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT)
            ->withOptions($streamed ? ['stream' => true, 'read_timeout' => self::TIMEOUT] : []);
    }

    /** @return array<string, mixed> the token stays out of dumps */
    public function __debugInfo(): array
    {
        return ['url' => $this->url, 'configured' => $this->configured()];
    }
}
