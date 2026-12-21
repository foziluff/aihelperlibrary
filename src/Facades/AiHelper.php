<?php

namespace Foziluff\AiHelper\Facades;

use Foziluff\AiHelper\Services\AiHelperService;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Foziluff\AiHelper\Support\AiAnswer ask(string $message, string|int|array<string, scalar|null> $user, array<string, scalar|null> $context = [], iterable<\Foziluff\AiHelper\Support\Tool|array<array-key, mixed>> $tools = [], ?string $conversation = null, array<string, string|null> $labels = [], bool $wait = false, ?\Closure(string): void $onText = null)
 * @method static \Foziluff\AiHelper\Support\AiAnswer reply(\Foziluff\AiHelper\Support\AiAnswer $answer, array<string, mixed> $results, bool $wait = false, ?\Closure(string): void $onText = null)
 * @method static bool configured()
 * @method static string host()
 *
 * @see AiHelperService
 */
class AiHelper extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return AiHelperService::class;
    }
}
