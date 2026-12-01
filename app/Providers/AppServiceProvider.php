<?php

namespace App\Providers;

use App\Services\WbApiClientFactory;
use App\Services\WbRecordMapper;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Клиент WB API всегда создаётся под конкретный аккаунт через фабрику,
        // поэтому здесь нет обращений к БД при загрузке приложения.
        $this->app->singleton(WbApiClientFactory::class);
        $this->app->singleton(WbRecordMapper::class);
    }

    public function boot(): void
    {
        //
    }
}
