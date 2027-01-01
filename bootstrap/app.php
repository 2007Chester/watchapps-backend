<?php

use App\Console\Commands\ExpireBonusBatches;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->group('api', [
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\SetLocale::class,
        ]);

        // Регистрация middleware для ролей
        $middleware->alias([
            'role' => \App\Http\Middleware\RoleMiddleware::class,
        ]);

        // Настройка аутентификации для API: возвращать JSON вместо редиректа
        $middleware->redirectGuestsTo(function ($request) {
            // Для API-запросов возвращаем null (не редиректим)
            if ($request->expectsJson() || $request->is('api/*')) {
                return null;
            }

            // Для web-запросов можно вернуть маршрут логина, если он есть
            return '/login';
        });
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Для API-запросов возвращаем JSON вместо редиректа при неаутентификации
        $exceptions->shouldRenderJsonWhen(function ($request, Throwable $e) {
            return $request->expectsJson() || $request->is('api/*');
        });
    })
    ->withSchedule(function (Schedule $schedule) {
        $schedule->command('watchapps:notify-active-discounts')->everyFiveMinutes();
        $schedule->command('watchapps:expire-discounts')->everyFiveMinutes();
        $schedule->command(ExpireBonusBatches::class)->everyFiveMinutes()->withoutOverlapping();
        $schedule->command('watchapps:push-awtrix-income')->everyTenMinutes()->withoutOverlapping();
        $schedule->command('watchapps:expire-banners')->dailyAt('00:10')->timezone(config('app.timezone'));
        $schedule->command('watchapps:prune-user-notifications')
            ->dailyAt('04:40')
            ->timezone(config('app.timezone'))
            ->withoutOverlapping();
        // Сиротские аплоады (старые нормализации APK и т.п.) — раз в неделю
        $schedule->command('watchapps:prune-orphan-uploads --days=14')
            ->weeklyOn(1, '03:40')
            ->timezone(config('app.timezone'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/prune-orphan-uploads.log'));
        $schedule->command('watchapps:refresh-monthly-banner')->monthlyOn(1, '00:00')->timezone(config('app.timezone'));
        $schedule->command('watchapps:send-weekly-best-watchface')
            ->weeklyOn(0, '12:00')
            ->timezone(config('app.timezone'))
            ->withoutOverlapping();
        $schedule->command('watchapps:send-monthly-best-watchface')
            ->monthlyOn(5, '12:00')
            ->timezone(config('app.timezone'))
            ->withoutOverlapping();
        $schedule->command('watchapps:backup-database')
            ->dailyAt('02:30')
            ->timezone(config('app.timezone'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/backup-database.log'));
        $schedule->command('vip:charge-due')
            ->dailyAt('03:15')
            ->timezone(config('app.timezone'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/vip-charge-due.log'));
        $schedule->command('watchapps:heal-telegram')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/heal-telegram.log'));
        // Sales-бот: входящие апдейты (кнопки модерации показов) через getUpdates —
        // Telegram не достучаться до webhook (Connection timed out).
        $schedule->command('watchapps:poll-telegram-sales')
            ->everyMinute()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/poll-telegram-sales.log'));
        $schedule->command('watchapps:heal-max')
            ->everyFiveMinutes()
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/heal-max.log'));
        // Temp-каталоги компилятора циферблатов старше 3 суток (не трогает uploads)
        $schedule->exec(
            'find '.storage_path('app/watchface-constructor/compiler')
            .' -mindepth 1 -maxdepth 1 -type d -mtime +3 -print0'
            .' | xargs -0 -r rm -rf'
        )
            ->dailyAt('04:15')
            ->timezone(config('app.timezone'))
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/cleanup-compiler.log'));
    })
    ->create();
