<?php

namespace Foziluff\AiHelper;

use Foziluff\AiHelper\Services\AiHelperService;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class AiHelperServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/aihelper.php', 'aihelper');

        $this->app->singleton(AiHelperService::class, function (Application $app) {
            $config = $app->make(Repository::class);
            $url = $config->get('aihelper.url');
            $token = $config->get('aihelper.token');

            return new AiHelperService(is_string($url) ? $url : null, is_string($token) ? $token : null);
        });
    }

    public function boot(): void {}
}
