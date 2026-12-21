<?php

namespace Foziluff\AiHelper\Services;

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
use Foziluff\AiHelper\Support\AiAnswer;
use Foziluff\AiHelper\Support\AiToolCall;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Symfony\Component\HttpFoundation\Response as Status;

/**
 * AIHelper: `POST /api/v1/chat` by a project's token, the answer read as NDJSON (`text` pieces, then
 * `done`, `tool_calls` or `error`). The token picks the project, and with it the prompt, the model and
 * the limits: this client knows no prompt. AIHelper keeps the conversation by its UUID; functions are
 * declared by you in the request, the model's calls come back to you, their results go back in reply().
 *
 * Retries never ask twice: an answer that never started is asked again (AIHelper neither keeps nor
 * counts what it did not answer), a broken answer only for a question (its history is kept on success
 * only), function results never (AIHelper takes them once). The log never holds the token, the message,
 * the answer or the user.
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

    /** Seconds to connect, and for the whole answer: AIHelper stops asking the model after 150 seconds. */
    private const int CONNECT_TIMEOUT = 10;

    private const int TIMEOUT = 200;

    /** Bounds AIHelper holds a question to (ChatRequest), checked here where a mistake would cost a request. */
    private const int MAX_MESSAGE = 4_000;

    private const int MAX_BODY = 1_048_576;

    private const int MAX_CALLS = 8;

    /** The end user's id: an internal id, never an email or a phone (AIHelper keeps it in its journal). */
    private const string USER_ID = '/^[A-Za-z0-9._:\-]{1,64}$/D';

    /** Guzzle 7 also calls these a connection failure, though the request was sent. */
    private const string SENT_FAILURES = '/Operation timed out|Empty reply from server/i';

    /** Hosts an http URL may point to: the token never crosses a network in clear text. */
    private const array LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];

    private const string EVENT_TEXT = 'text';

    private const string EVENT_TOOL_CALLS = 'tool_calls';

    private const string EVENT_DONE = 'done';

    private const string EVENT_ERROR = 'error';

    private const int JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private const string LOG = '[AI] AIHelper';

    public function __construct(
        private ?string $url,
        #[\SensitiveParameter] private ?string $token,
    ) {}

    /** The same client for another AIHelper project of this application: its own token, prompt and limits. */
    public function withToken(#[\SensitiveParameter] ?string $token): self
    {
        return new self($this->url, $token);
    }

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
     * A question. The answer comes whole: the model's text and the calls of your functions it asked for.
     *
     * @param  string|int|array<string, scalar|null>  $user  the asking user: an internal id, or `['id' => …, 'name' => …]` with any fields the prompt uses
     * @param  array<string, scalar|null>  $context  values of the prompt (`{{context.page}}`); the text to answer goes in `$message`
     * @param  iterable<array<array-key, mixed>|string>  $tools  your functions: declarations as AIHelper takes them, or paths to JSON files of them
     * @param  string|null  $conversation  the UUID of a conversation to go on; null starts a new one
     * @param  array<string, string|null>  $labels  labels of your interface in the user's language (`{{label.all.settings}}`)
     * @param  bool  $wait  wait out limits and overloads, up to 3 minutes (queues, cron); a page had better get the error at once
     *
     * @throws AiHelperException any failure, by its class
     * @throws InvalidArgumentException a mistake in the call: the user id, the conversation, a tool file
     */
    public function ask(string $message, string|int|array $user, array $context = [], iterable $tools = [], ?string $conversation = null, array $labels = [], bool $wait = false): AiAnswer
    {
        $this->assertConfigured();
        $conversation ??= (string) Str::uuid();
        if (! Str::isUuid($conversation)) {
            throw new InvalidArgumentException('The conversation must be a UUID.');
        }
        $user = $this->user($user);
        if (trim($message) === '' || mb_strlen($message) > self::MAX_MESSAGE) {
            throw new AiHelperInvalidRequestException(['message' => ['The message must be 1-'.self::MAX_MESSAGE.' characters.']]);
        }

        $body = array_filter([
            'conversation' => $conversation,
            'message' => $message,
            'user' => $user,
            'context' => $context,
            'labels' => $labels,
            'tools' => $this->tools($tools),
        ], fn (mixed $value) => $value !== []);

        return $this->send($body, $conversation, $user['id'], $wait);
    }

    /**
     * The results of the calls the model waits for, and its next answer.
     *
     * @param  array<string, mixed>  $results  by call id, or by function name when the answer has one call of it;
     *                                         any JSON value, `['error' => '…']` tells the model why there is none
     *
     * @throws AiHelperException any failure, by its class
     */
    public function reply(AiAnswer $answer, array $results, bool $wait = false): AiAnswer
    {
        $this->assertConfigured();
        if ($answer->calls === []) {
            throw new AiHelperNoPendingCallsException;
        }

        $names = [];
        foreach ($answer->calls as $call) {
            $names[$call->id] = $call->name;
        }
        $given = [];
        foreach ($results as $key => $result) {
            $key = (string) $key;
            $byName = array_keys($names, $key, true);
            $id = isset($names[$key]) ? $key : (count($byName) === 1 ? $byName[0] : null);
            if ($id === null || array_key_exists($id, $given)) {
                throw new AiHelperToolResultsMismatchException;
            }
            $given[$id] = $result;
        }
        if (count($given) !== count($names)) {
            throw new AiHelperToolResultsMismatchException;
        }

        return $this->send([
            'conversation' => $answer->conversation,
            'user' => ['id' => $answer->userId],
            'tool_results' => array_map(fn (string $id) => ['id' => $id, 'result' => $given[$id]], array_keys($names)),
        ], $answer->conversation, $answer->userId, $wait);
    }

    /**
     * One turn: the request, with its retries.
     *
     * @param  array<string, mixed>  $body
     */
    private function send(array $body, string $conversation, string $userId, bool $wait): AiAnswer
    {
        $payload = json_encode($body, self::JSON);
        if ($payload === false) {
            throw new InvalidArgumentException('The request cannot be encoded as JSON: '.json_last_error_msg());
        }
        if (strlen($payload) > self::MAX_BODY) {
            throw new AiHelperRequestTooLargeException;
        }
        $question = isset($body['message']);

        $attempt = 0;
        $waits = 0;
        while (true) {
            $attempt++;
            $started = hrtime(true);
            $outcome = $this->attempt($payload);

            if ($outcome instanceof AiAnswer) {
                Log::info(self::LOG.' answered', ['conversation' => $conversation, 'attempt' => $attempt, 'calls' => count($outcome->calls), 'ms' => intdiv(hrtime(true) - $started, 1_000_000)]);

                return new AiAnswer($conversation, $userId, $outcome->text, $outcome->calls);
            }

            ['failure' => $failure, 'retryable' => $retryable, 'status' => $status, 'answered' => $answered] = $outcome;
            $again = $retryable && (! $answered || $question);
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
     * One request and its answer (without the conversation, set by send()), or why there is none.
     *
     * @return AiAnswer|array{failure: AiHelperException, retryable: bool, status: int|null, answered: bool}
     */
    private function attempt(string $payload): AiAnswer|array
    {
        try {
            $response = $this->client()->withBody($payload, 'application/json')->post(self::PATH);
        } catch (ConnectionException $e) {
            // Sent again only when it never left: a timed out question may be answered and kept already.
            $previous = $e->getPrevious();
            $notSent = $previous instanceof ConnectException && preg_match(self::SENT_FAILURES, $previous->getMessage()) !== 1;

            return ['failure' => new AiHelperUnavailableException, 'retryable' => $notSent, 'status' => null, 'answered' => false];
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

        $text = '';
        foreach (explode("\n", $response->body()) as $line) {
            try {
                $event = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }
            if (! is_array($event)) {
                continue;
            }
            switch ($event['type'] ?? null) {
                case self::EVENT_TEXT:
                    $text .= is_string($event['text'] ?? null) ? $event['text'] : '';
                    break;
                case self::EVENT_DONE:
                    return new AiAnswer('', '', $text);
                case self::EVENT_TOOL_CALLS:
                    $calls = $this->calls($event['calls'] ?? null);

                    return $calls === null
                        ? ['failure' => new AiHelperUnavailableException, 'retryable' => true, 'status' => $status, 'answered' => true]
                        : new AiAnswer('', '', $text, $calls);
                case self::EVENT_ERROR:
                    $failure = $this->failure($event['code'] ?? null, null, null);

                    return ['failure' => $failure, 'retryable' => $failure->retryable() && ($event['retryable'] ?? true) !== false, 'status' => $status, 'answered' => true];
                default:
                    // An event of a newer AIHelper, or none: skipped.
            }
        }

        // No last event: the answer was cut off.
        return ['failure' => new AiHelperUnavailableException, 'retryable' => true, 'status' => $status, 'answered' => true];
    }

    /**
     * The calls of a `tool_calls` event, or null when it is not the documented one.
     *
     * @return list<AiToolCall>|null
     */
    private function calls(mixed $calls): ?array
    {
        if (! is_array($calls) || ! array_is_list($calls) || $calls === [] || count($calls) > self::MAX_CALLS) {
            return null;
        }

        $parsed = [];
        foreach ($calls as $call) {
            $id = is_array($call) ? $call['id'] ?? null : null;
            $name = is_array($call) ? $call['name'] ?? null : null;
            $args = is_array($call) ? $call['args'] ?? [] : null;
            if (! is_string($id) || $id === '' || ! is_string($name) || ! is_array($args) || ($args !== [] && array_is_list($args))) {
                return null;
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

    /**
     * @param  string|int|array<string, scalar|null>  $user
     * @return array{id: string}&array<string, scalar|null>
     */
    private function user(string|int|array $user): array
    {
        $user = is_array($user) ? $user : ['id' => $user];
        $id = $user['id'] ?? null;
        if ((! is_string($id) && ! is_int($id)) || preg_match(self::USER_ID, (string) $id) !== 1) {
            throw new InvalidArgumentException("The user id must be 1-64 latin letters, digits, '.', '_', ':' or '-': an internal id, never an email or a phone.");
        }

        return ['id' => (string) $id] + $user;
    }

    /**
     * Declarations as AIHelper takes them; a string is the path to a JSON file of one.
     *
     * @param  iterable<array<array-key, mixed>|string>  $tools
     * @return list<array<array-key, mixed>>
     */
    private function tools(iterable $tools): array
    {
        $list = [];
        foreach ($tools as $tool) {
            if (is_string($tool)) {
                $json = is_file($tool) && is_readable($tool) ? file_get_contents($tool) : false;
                $tool = is_string($json) ? json_decode($json, true) : null;
                if (! is_array($tool) || array_is_list($tool)) {
                    throw new InvalidArgumentException('A tool file must be readable and hold one JSON object.');
                }
            }
            $list[] = $tool;
        }

        return $list;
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

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $this->url, '/'))
            ->withToken((string) $this->token)
            ->accept('application/x-ndjson, application/json')
            // AIHelper's messages are not used: the exception class is the reason.
            ->withHeaders(['Accept-Language' => 'en'])
            // A redirect would turn the POST into a GET or carry the token to another host.
            ->withoutRedirecting()
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->timeout(self::TIMEOUT);
    }

    /** @return array<string, mixed> the token stays out of dumps */
    public function __debugInfo(): array
    {
        return ['url' => $this->url, 'configured' => $this->configured()];
    }
}
