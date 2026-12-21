<?php

namespace Foziluff\AiHelper\Tests;

use Foziluff\AiHelper\Exceptions\AiHelperException;
use Foziluff\AiHelper\Exceptions\AiHelperInvalidRequestException;
use ReflectionClass;

class PackageTest extends TestCase
{
    /** @return list<class-string<AiHelperException>> */
    private function exceptions(): array
    {
        $classes = [];
        foreach (glob(__DIR__.'/../src/Exceptions/*Exception.php') ?: [] as $file) {
            $class = 'Foziluff\\AiHelper\\Exceptions\\'.basename($file, '.php');
            if ($class !== AiHelperException::class && is_subclass_of($class, AiHelperException::class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    public function test_every_reason_has_its_own_class_with_a_short_english_message(): void
    {
        $messages = [];
        foreach ($this->exceptions() as $class) {
            $e = $class === AiHelperInvalidRequestException::class ? new $class(['field' => ['x']]) : new $class;
            $this->assertFalse((new ReflectionClass($class))->isAbstract());
            $this->assertMatchesRegularExpression('/^[A-Z][A-Za-z0-9_ :,.\-\/()`]{5,100}\.$/', $e->getMessage(), $class);
            $messages[] = $e->getMessage();
        }

        $this->assertCount(17, $messages);
        $this->assertSame($messages, array_values(array_unique($messages)));
        $this->assertTrue((new ReflectionClass(AiHelperException::class))->isAbstract());
    }

    public function test_only_reasons_that_pass_with_time_are_retryable(): void
    {
        $retryable = [];
        foreach ($this->exceptions() as $class) {
            if ((new $class)->retryable()) {
                $retryable[] = class_basename($class);
            }
        }
        sort($retryable);

        $this->assertSame(['AiHelperBusyException', 'AiHelperFailedException', 'AiHelperInProgressException', 'AiHelperRateLimitedException', 'AiHelperUnavailableException'], $retryable);
    }

    public function test_the_config_holds_only_the_url_and_the_token_from_env(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../config/aihelper.php');

        /** @var array<string, mixed> $config */
        $config = require __DIR__.'/../config/aihelper.php';

        $this->assertSame(['url', 'token'], array_keys($config));
        $this->assertSame(2, substr_count($source, 'env('));
        $this->assertStringContainsString("env('AIHELPER_URL', 'https://aihelper.anzob.com')", $source);
        $this->assertStringContainsString("env('AIHELPER_TOKEN')", $source);
    }

    public function test_laravel_discovers_the_provider_and_the_facade(): void
    {
        /** @var array{extra: array{laravel: array{providers: list<string>, aliases: array<string, string>}}} $composer */
        $composer = json_decode((string) file_get_contents(__DIR__.'/../composer.json'), true);

        foreach ($composer['extra']['laravel']['providers'] as $provider) {
            $this->assertTrue(class_exists($provider), $provider);
        }
        $this->assertSame(['AiHelper' => 'Foziluff\\AiHelper\\Facades\\AiHelper'], $composer['extra']['laravel']['aliases']);
        $this->assertTrue(class_exists($composer['extra']['laravel']['aliases']['AiHelper']));
    }
}
