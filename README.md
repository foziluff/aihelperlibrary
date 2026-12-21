# AIHelper for Laravel

Ask [AIHelper](https://aihelper.anzob.com) in one line: the answer comes whole, with the function calls of the model.

```php
$answer = AiHelper::ask('How many apartments were sold this quarter?', user: $user->id);
```

## Features

- **One line**: `AiHelper::ask($message, $user)` returns the text and the function calls. A new conversation is started for you; pass one to go on.
- **Function calls in one line**: `$answer->onlyCall('verdict')` is the verdict, or null when the model answered anything else.
- **Functions your way**: a builder with AIHelper's types (`integer`, `number`, `string`, `enum`, `date`, `boolean`), or a declaration as is from an array or a JSON file (`verdict-tool.json`). Mistakes throw at once, not as a 422 later.
- **Runs the functions for you**: give a function a handler, and the library runs it, sends the result and returns the model's next answer. Or reply yourself with `AiHelper::reply()`.
- **Retries that never ask twice**: a failed model or an outage is retried with a backoff; a limit or an overload is waited out with `wait: true` (queues, cron). A question is never asked again once its answer may have been kept, and function results are never sent twice.
- **Streaming**: `onText` gets each piece of the text as it comes.
- **Clear errors**: every reason has its own exception class, with `retryable()`. No translations: your project writes its own texts.
- **Secure**: the token goes in the header only, never over plain http to another machine, and is never followed through a redirect. The log never holds the token, the message, the answer or the user.
- **Zero config**: two lines in `.env`. Works with `config:cache` and Octane (one stateless service).
- **Testable**: `Http::fake()` with ready AIHelper answers (`FakeAnswer`).

## Requirements

- PHP 8.3+
- Laravel 11.x (or higher)

## Installation

```bash
composer require foziluff/aihelperlibrary
```

Until the package is on Packagist, add the repository to your `composer.json` first:

```json
"repositories": [
    {"type": "vcs", "url": "https://github.com/foziluff/aihelperlibrary"}
]
```

## Configuration

Add the project's token to `.env`:

```env
AIHELPER_TOKEN=aih_xxxxxxxxxxxxxxxx
```

That's it. The token picks the project in AIHelper, with its prompt, model and limits. Another installation of AIHelper:

```env
AIHELPER_URL=https://ai.example.com
```

The URL must be `https://`; plain `http://` is accepted for this machine only (`http://127.0.0.1:8011` in local development).

## Usage

### Ask a question

```php
use Foziluff\AiHelper\Facades\AiHelper;

$answer = AiHelper::ask('How many sales this month?', user: ['id' => $user->id, 'name' => $user->name]);

$answer->text;          // "37 apartments, 2.4 M$."
(string) $answer;       // the same
$answer->conversation;  // the UUID of the conversation
```

- `user` is the asking user: an internal id (`42`, `client-42`), or an array with `id` and any fields your prompt uses (`{{user.name}}`). Never an email or a phone: the id is kept in AIHelper's journal.
- `context` holds values of the prompt (`{{context.page}}`): up to 20 fields of up to 50 000 characters.
- `labels` holds labels of your interface in the user's language (`{{label.all.settings}}`).

### Go on with a conversation

AIHelper keeps the history (10 pairs, 2 hours) by the conversation's UUID:

```php
$first = AiHelper::ask('Sales this month?', user: $user->id);
$next = AiHelper::ask('And last month?', user: $user->id, conversation: $first->conversation);
```

### Declare functions

```php
use Foziluff\AiHelper\Support\Tool;

$report = Tool::make('sales_report', 'Apartments sold and revenue over the last months.')
    ->enum('period', 'Months back.', ['3', '6', '12'], required: true)
    ->integer('building_id', 'One building.', 1, 999_999)
    ->number('min_share', 'Smallest share of payment.', 0, 1)
    ->string('note', 'A note.', max: 200)
    ->date('from', 'First day.')
    ->boolean('paid', 'Fully paid only.');

$answer = AiHelper::ask('Sales over the quarter?', user: $user->id, tools: [$report]);

if ($call = $answer->call('sales_report')) {
    $call->arg('period');       // "3": checked by AIHelper against the declaration
    $call->arg('building_id');  // null: a missing optional argument
}
```

Enum values may be a backed enum: `->enum('status', 'Status.', OrderStatus::class)`.

A declaration as is, from a JSON file or an array:

```php
Tool::fromFile(resource_path('aihelper/verdict-tool.json'));
Tool::fromArray(['name' => 'now', 'description' => 'The current time.']);
```

A tool is immutable: keep it in a static or a constant and reuse it.

### Send function results

```php
$answer = AiHelper::ask('Sales over the quarter?', user: $user->id, tools: [$report]);

if ($answer->hasCalls()) {
    $call = $answer->call('sales_report');
    $answer = AiHelper::reply($answer, [
        $call->id => $sales->report($user, $call->arg('period')),
    ]);
}

echo $answer->text; // "37 apartments over the quarter."
```

Results go by call id, or by function name when the answer has one call of it (`['sales_report' => $data]`). Any JSON value is a result; `['error' => 'Not open to this user.']` tells the model why there is none. Exactly one result per call is needed.

### Let the library run the functions

```php
use Foziluff\AiHelper\Exceptions\ToolRefusedException;

$report = Tool::make('sales_report', 'Apartments sold over the last months.')
    ->enum('period', 'Months back.', ['3', '6', '12'], required: true)
    ->using(function (array $args) use ($user, $sales) {
        if (! $user->can('view-sales')) {
            throw new ToolRefusedException('Not open to this user.'); // the model gets this text
        }

        return $sales->report($user, $args['period']);
    });

$answer = AiHelper::ask('Sales over the quarter?', user: $user->id, tools: [$report]);
$answer->text; // the final answer: the calls were run and answered here
```

A handler gets the arguments and the `AiToolCall`. Any other exception it throws is reported (`report()`), and the model gets a neutral refusal. Calls of functions without a handler come back in `$answer->calls` as usual.

### Stream the text

```php
return response()->stream(function () use ($question, $user) {
    AiHelper::ask($question, user: $user->id, onText: function (string $piece) {
        echo $piece;
        ob_flush();
        flush();
    });
});
```

### In queues and cron jobs

On a page it is better to show the error at once. In the background, wait out the limits and overloads (up to 3 minutes):

```php
AiHelper::ask($text, user: $id, tools: [$verdict], wait: true);
```

A check usually takes seconds, but one request may take up to 200 (AIHelper stops asking the model after 150), and with every wait and retry a call may last about 20 minutes at worst. Give the job a `$timeout` to match, or ask without `wait` and `release()` the job on a retryable failure (see Error Handling).

### SMS campaign moderation (`verdict`)

The model of the SMS Rason moderation project answers only with one call of `verdict`. Put [`verdict-tool.json`](https://github.com/foziluff/aihelperlibrary/blob/main/tests/fixtures/verdict-tool.json) into `resource_path('aihelper/verdict-tool.json')` and check each campaign in the background, with a new conversation every time (the default):

```php
use Foziluff\AiHelper\Exceptions\AiHelperException;
use Foziluff\AiHelper\Facades\AiHelper;
use Foziluff\AiHelper\Support\Tool;

try {
    $verdict = AiHelper::ask($campaign->text,
        user: ['id' => "client-{$client->id}", 'name' => $client->name],
        context: [
            'sender' => $campaign->sender->name,
            'recipients' => $campaign->recipients_count,
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
        ],
        tools: [Tool::fromFile(resource_path('aihelper/verdict-tool.json'))],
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
    $verdict->arg('language');       // the language of the text, in Russian
    $verdict->arg('translation');    // a Russian translation, or null
    $verdict->arg('reason');         // for the administrator, in Russian
    $verdict->arg('client_message'); // for reject: the reason for the client, or null
}
```

- The campaign text goes in the message only, never in `context`: `context` is a part of the prompt.
- The verdict is the end of the check: no results are sent back.
- Treat anything else as manual review: a null verdict, an exception, a value you do not know. Approve automatically only `approve` with `risk = low` and `category = ok`, and only when your settings allow it.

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

## Validation

```php
use Foziluff\AiHelper\Rules\AiMessage;

public function rules(): array
{
    return [
        'question' => ['required', 'string', new AiMessage], // 1-4000 characters, not blank
    ];
}
```

## Error Handling

Every error extends `Foziluff\AiHelper\Exceptions\AiHelperException`. The exception **class** tells the reason; the user-facing text is yours, in your project's language. `getMessage()` is a short English text for logs. `retryable()` tells whether asking again later may pass.

| Exception | When | Retryable |
|---|---|---|
| `AiHelperNotConfiguredException` | `AIHELPER_TOKEN` is not set, or `AIHELPER_URL` is not https | no |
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

Mistakes in your code (a user id that is an email, a conversation that is not a UUID, a wrong tool declaration) throw `InvalidArgumentException`.

What the library retries by itself:

- `failed`, a 5xx without a code (nginx, a deploy) and a connection that never opened: 3 attempts, 2 and 5 seconds apart.
- `busy`, `rate_limited`, `in_progress`: only with `wait: true`, 10, 20, 30, 60 and 60 seconds.
- A timeout is not retried: the question may already be answered and kept.
- An answer that broke off is asked again only for a question whose text nobody has seen yet; function results are never sent twice.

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
    $verdict = AiHelper::ask($text, user: $id, tools: [$tool], wait: true)->onlyCall('verdict');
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

The `AiMessage` rule has an English message by default, like Laravel's own rules. To translate it, add the English text as a key to your project's `lang/<locale>.json`:

```json
{
    "The :attribute must be 1-4000 characters.": "Поле :attribute: от 1 до 4000 символов."
}
```

## Testing

The package uses Laravel's HTTP client, so `Http::fake()` is all you need in tests. `FakeAnswer` builds AIHelper's answers:

```php
use Foziluff\AiHelper\Testing\FakeAnswer;

Http::fake([
    '*/api/v1/chat' => FakeAnswer::call('verdict', ['decision' => 'approve', 'risk' => 'low', 'category' => 'ok']),
]);

$verdict = AiHelper::ask('20% off until Sunday!', user: 'client-1', tools: [$tool])->onlyCall('verdict');

$this->assertSame('approve', $verdict->arg('decision'));
Http::assertSent(fn ($request) => $request['message'] === '20% off until Sunday!');
```

```php
FakeAnswer::text('Sold ', '37 apartments.');            // a text answer, in pieces
FakeAnswer::calls([['id' => 'call_1_1', 'name' => 'a'], ['id' => 'call_1_2', 'name' => 'b']]);
FakeAnswer::error('busy', 429, retryable: true);         // an error before the answer
FakeAnswer::brokenOff('failed', retryable: true);        // an answer that broke off
Http::sequence([FakeAnswer::call('report'), FakeAnswer::text('Done.')]); // a function, then the answer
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
