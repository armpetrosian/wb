<?php

use Illuminate\Support\Facades\Schedule;

// Обновление данных WB для всех активных аккаунтов дважды в день: 01:00 и 13:00 по МСК.
// Запуск планировщика — сервис `scheduler` в docker-compose (php artisan schedule:work).
Schedule::command('wb:update-daily --all-accounts')
    ->twiceDaily(1, 13)
    ->timezone('Europe/Moscow')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/wb-update.log'));
