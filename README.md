# AIHelper for Laravel

Ask [AIHelper](https://aihelper.anzob.com) in one line: the answer comes whole, with the function calls of the model.

```php
$answer = AiHelper::ask('How many apartments were sold this quarter?', user: $user->id);
```

The prompt, the model and the limits live in AIHelper, in a project; the project's token picks them. This library knows no prompt: one client for any project and any prompt.

## Features

- **One line**: `AiHelper::ask($message, $user)` returns the text and the function calls. A new conversation is started for you; pass one to go on.
- **Your functions**: declarations as AIHelper takes them, as arrays or JSON files. `$answer->onlyCall('verdict')` takes a single call in one line, `AiHelper::reply()` sends the results back.
- **Several projects in one app**: `AiHelper::withToken($token)` asks another project with its own prompt.
- **Retries that never ask twice**: a failed model or an outage is retried with a backoff; a limit or an overload is waited out with `wait: true` (queues, cron). A timeout is not retried, and function results are never sent twice.
- **Clear errors**: every reason has its own exception class, with `retryable()`. No translations: your project writes its own texts.
- **Secure**: the token goes in the header only, never over plain http to another machine, and never through a redirect. The log never holds the token, the message, the answer or the user.
- **Zero config**: one line in `.env`. Works with `config:cache` and Octane.

## Requirements

- PHP 8.3+
- Laravel 11.x (or higher)

## Installation

```bash
composer require foziluff/aihelperlibrary
```

## Configuration

Add the project's token to `.env`:

```env
AIHELPER_TOKEN=aih_xxxxxxxxxxxxxxxx
```

That's it. Another installation of AIHelper (`https://` only; plain `http://` only to this machine, as `http://127.0.0.1:8011` in local development):

```env
AIHELPER_URL=https://ai.example.com
```

## Usage

### Ask a question

```php
use Foziluff\AiHelper\Facades\AiHelper;

$answer = AiHelper::ask('How many sales this month?', user: ['id' => $user->id, 'name' => $user->name]);

$answer->text;          // "37 apartments, 2.4 M$."
(string) $answer;       // the same
$answer->conversation;  // the UUID of the conversation
```

- `user` is the asking user: an internal id (`42`, `client-42`), or an array with `id` and any fields your prompt uses (`{{user.name}}`). Never an email or a phone: AIHelper keeps the id in its journal. Its limits count per user.
- `context` holds values of the prompt (`{{context.page}}`): up to 20 fields of up to 50 000 characters. The text to answer goes in the message, never in `context`.
- `labels` holds labels of your interface in the user's language (`{{label.all.settings}}`).

### Go on with a conversation

AIHelper keeps the history (10 pairs, 2 hours) by the conversation's UUID:

```php
$first = AiHelper::ask('Sales this month?', user: $user->id);
$next = AiHelper::ask('And last month?', user: $user->id, conversation: $first->conversation);
```

### Functions

Declare your functions as AIHelper takes them: an array, or the path to a JSON file of one. Parameter types are `integer` and `number` (with `min` and `max`), `string` (with `max`), `enum` (with `values`), `date` (`YYYY-MM-DD`) and `boolean`; `required: true` makes one required.

```php
$report = [
    'name' => 'sales_report',
    'description' => 'Apartments sold and revenue over the last months.',
    'parameters' => [
        'period' => ['type' => 'enum', 'values' => ['3', '6', '12'], 'required' => true, 'description' => 'Months back.'],
        'building_id' => ['type' => 'integer', 'min' => 1, 'max' => 999999, 'description' => 'One building.'],
    ],
];

$answer = AiHelper::ask('Sales over the quarter?', user: $user->id, tools: [$report, resource_path('ai/debts.json')]);

if ($call = $answer->call('sales_report')) {
    $call->arg('period');       // "3": already checked by AIHelper against the declaration
    $call->arg('building_id');  // null: a missing optional argument
}
```

Send the results, and get the model's next answer:

```php
$answer = AiHelper::reply($answer, [
    'sales_report' => $sales->report($user, $call->arg('period')),
]);

$answer->text; // "37 apartments over the quarter."
```

Results go by function name when the answer has one call of it, or by call id (`$call->id`). Any JSON value is a result; `['error' => 'Not open to this user.']` tells the model why there is none. Exactly one result per call is needed.

### Example: a chat assistant with functions

```php
$tools = [resource_path('ai/sales_report.json'), resource_path('ai/debts.json')];

$answer = AiHelper::ask($request->question, user: $user->id, tools: $tools, conversation: $request->conversation);

while ($answer->hasCalls()) {
    $results = [];
    foreach ($answer->calls as $call) {
        $results[$call->id] = match ($call->name) {
            'sales_report' => $sales->report($user, $call->arg('period')),
            'debts' => $user->can('view-debts') ? $debts->of($call->arg('client_id')) : ['error' => 'Not open to this user.'],
            default => ['error' => 'No such function.'],
        };
    }
    $answer = AiHelper::reply($answer, $results);
}

return ['text' => $answer->text, 'conversation' => $answer->conversation];
```

AIHelper lets the model call functions in 5 turns at most, so the loop ends.

### Example: classify or extract in one call

The project's prompt tells the model to answer with one call; the call's arguments are the result:

```php
$ticket = AiHelper::ask($email->body, user: "mail-{$email->id}", tools: [[
    'name' => 'classify',
    'description' => 'The category of the support email and the order number in it.',
    'parameters' => [
        'category' => ['type' => 'enum', 'values' => ['delivery', 'refund', 'other'], 'required' => true, 'description' => 'The topic.'],
        'order' => ['type' => 'integer', 'min' => 1, 'max' => 99999999, 'description' => 'The order number, if any.'],
    ],
]])->onlyCall('classify');

$ticket?->arg('category'); // "refund"; null when the model answered anything else
```

### Example: SMS campaign moderation (`verdict`)

The model of the moderation project answers only with one call of `verdict` (`verdict-tool.json` from the project's docs, put in `resource_path('ai/verdict-tool.json')`). Check each campaign in the background, with a new conversation every time (the default):

```php
use Foziluff\AiHelper\Exceptions\AiHelperException;

try {
    $verdict = AiHelper::ask($campaign->text,
        user: ['id' => "client-{$client->id}", 'name' => $client->name],
        context: [
            'sender' => $campaign->sender->name,
            'recipients' => $campaign->recipients_count,
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
        ],
        tools: [resource_path('ai/verdict-tool.json')],
        wait: true,
    )->onlyCall('verdict');
} catch (AiHelperException $e) {
    $verdict = null; // manual review; $e->retryable() tells whether to check again later
}

if ($verdict === null) {
    // anything but exactly one `verdict` call: manual review
} else {
    $verdict->arg('decision');       // approve | review | reject
    $verdict->arg('risk');           // low | medium | high
    $verdict->arg('category');       // ok, fraud_phishing, gambling, …
    $verdict->arg('reason');         // for the administrator
    $verdict->arg('client_message'); // for reject: the reason for the client, or null
}
```

The verdict is the end of the check: no results are sent back.

### Several projects in one app

Each AIHelper project has its own token, prompt and limits. The default one comes from `AIHELPER_TOKEN`; ask another with its token:

```php
// .env: AIHELPER_CHAT_TOKEN=aih_…   config/services.php: 'aihelper_chat' => ['token' => env('AIHELPER_CHAT_TOKEN')]
$chat = AiHelper::withToken(config('services.aihelper_chat.token'));

$answer = $chat->ask($question, user: $user->id, tools: $tools);
$answer = $chat->reply($answer, $results); // the same project: reply with the same client
```

### In queues and cron jobs

On a page it is better to show the error at once. In the background, wait out the limits and overloads (up to 3 minutes):

```php
AiHelper::ask($text, user: $id, tools: $tools, wait: true);
```

A question usually takes seconds, but one request may take up to 200 (AIHelper stops asking the model after 150), and with every wait and retry a call may last about 20 minutes at worst. Give the job a `$timeout` to match, or ask without `wait` and `release()` the job on a retryable failure (see Error Handling).

### Without the facade

```php
use Foziluff\AiHelper\Services\AiHelperService;

public function __construct(private AiHelperService $ai) {}

$this->ai->ask($question, user: $userId);
```

### Check whether AIHelper is configured

```php
if (AiHelper::configured()) {
    // ...
}

AiHelper::host(); // "aihelper.anzob.com": safe to show in an admin panel (the token is never exposed)
```

## Error Handling

Every error extends `Foziluff\AiHelper\Exceptions\AiHelperException`. The exception **class** tells the reason; the user-facing text is yours, in your project's language. `getMessage()` is a short English text for logs. `retryable()` tells whether asking again later may pass.

| Exception | When | Retryable |
|---|---|---|
| `AiHelperNotConfiguredException` | the token is not set, or the URL is not https | no |
| `AiHelperTokenRejectedException` | the token is wrong or revoked (401) | no |
| `AiHelperProjectDisabledException` | the project is disabled in AIHelper (403) | no |
| `AiHelperInvalidRequestException` | the request is invalid (422), the message is empty or over 4000 characters; fields in `$e->errors` | no |
| `AiHelperRequestTooLargeException` | the request is over 1 MB (413) | no |
| `AiHelperRateLimitedException` | a per-minute limit of the project or the user (429 `rate_limited`) | yes |
| `AiHelperDailyLimitException` | a daily limit or the token budget (429 `daily_limit`) | no |
| `AiHelperBusyException` | the model is overloaded (429 `busy`) | yes |
| `AiHelperInProgressException` | the previous answer to this user is still coming (429 `in_progress`) | yes |
| `AiHelperNoPendingCallsException` | no calls wait for results: expired (10 minutes) or answered (409) | no |
| `AiHelperToolResultsMismatchException` | not exactly one result per call (422) | no |
| `AiHelperProjectNotConfiguredException` | the project has no model provider or prompt (503) | no |
| `AiHelperRegionException` | the provider does not serve the server's country (503) | no |
| `AiHelperRelayException` | the proxy or relay to the provider failed (503) | no |
| `AiHelperNoAnswerException` | the model answered nothing: filtered or empty | no |
| `AiHelperFailedException` | the model failed (502 `failed`) | yes |
| `AiHelperUnavailableException` | AIHelper is unreachable, timed out, broke off or answered something undocumented | yes |

Mistakes in your code (a user id that is an email, a conversation that is not a UUID, a tool file that cannot be read) throw `InvalidArgumentException`.

What the library retries by itself:

- `failed`, a 5xx without a code (nginx, a deploy) and a connection that never opened: 3 attempts, 2 and 5 seconds apart.
- `busy`, `rate_limited`, `in_progress`: only with `wait: true`, after 10, 20, 30, 60 and 60 seconds.
- A timeout is not retried: the question may already be answered and kept.
- An answer that broke off is asked again for a question (AIHelper keeps only answered ones); function results are never sent twice.

The simple way: catch everything at once.

```php
use Foziluff\AiHelper\Exceptions\AiHelperException;

try {
    $answer = AiHelper::ask($question, user: $user->id);
} catch (AiHelperException $e) {
    report($e);
    return back()->withErrors(['question' => 'The assistant is unavailable, try again later']);
}
```

In a queue job:

```php
try {
    $verdict = AiHelper::ask($text, user: $id, tools: $tools)->onlyCall('verdict');
} catch (AiHelperException $e) {
    if ($e->retryable() && $this->attempts() < 3) {
        $this->release(300);

        return;
    }
    // manual review
}
```

Your own text for each reason, once, in `bootstrap/app.php`:

```php
use Foziluff\AiHelper\Exceptions;

->withExceptions(function (Exceptions $exceptions) {
    $exceptions->render(fn (Exceptions\AiHelperDailyLimitException $e) => response()->json(['message' => 'The daily limit of questions is reached'], 429));
    $exceptions->render(fn (Exceptions\AiHelperException $e) => response()->json(['message' => 'The assistant is unavailable, try again later'], $e->retryable() ? 503 : 424));
})
```

## Testing

The package uses Laravel's HTTP client, so `Http::fake()` is all you need in tests. AIHelper answers with one JSON event per line:

```php
Http::fake([
    '*/api/v1/chat' => Http::response(json_encode([
        'type' => 'tool_calls',
        'calls' => [['id' => 'call_1_1', 'name' => 'verdict', 'args' => ['decision' => 'approve', 'risk' => 'low', 'category' => 'ok']]],
    ])."\n"),
]);

$verdict = AiHelper::ask('20% off until Sunday!', user: 'client-1', tools: [$tool])->onlyCall('verdict');

$this->assertSame('approve', $verdict->arg('decision'));
Http::assertSent(fn ($request) => $request['message'] === '20% off until Sunday!');
```

Other answers:

```php
Http::response('{"type":"text","text":"Hello"}'."\n".'{"type":"done"}'."\n");                // a text answer
Http::response(['code' => 'busy', 'message' => '…', 'retryable' => true], 429);                   // an error before the answer
Http::response('{"type":"error","code":"failed","message":"…","retryable":true}'."\n");          // an answer that broke off
```

Use `Sleep::fake()` to skip the pauses between retries.

The package itself:

```bash
composer test
composer lint
composer analyse
```

## License

The MIT License (MIT).
