<?php

namespace App\Console\Commands;

use App\Models\Banner;
use App\Services\TelegramBotService;
use Illuminate\Console\Command;

class SendEditorChoiceBannerToTelegram extends Command
{
    protected $signature = 'telegram:send-editor-choice-banner {--banner= : ID баннера (по умолчанию — активный или последний)}';

    protected $description = 'Отправить пост с баннером «Выбор редакции» в Telegram (во все активные чаты бота рассылки)';

    public function handle(): int
    {
        $bannerId = $this->option('banner');
        $banner = $bannerId
            ? Banner::find($bannerId)
            : (Banner::where('is_active', true)->orderByDesc('id')->first()
                ?: Banner::orderByDesc('id')->first());

        if (! $banner) {
            $this->error('Баннер не найден.');

            return Command::FAILURE;
        }

        $bot = new TelegramBotService(config('services.telegram.broadcast_bot_token'), 'broadcast');
        if (! $bot->isEnabled()) {
            $this->error('Telegram-бот рассылки не настроен (TELEGRAM_BOT_TOKEN).');

            return Command::FAILURE;
        }

        $imageUrl = $this->ensureAbsoluteUrl($banner->image_url);
        $title = $banner->title ?: 'Выбор редакции';

        $this->info("Баннер: {$banner->id}, slug: {$banner->slug}, картинка: ".($imageUrl ? 'да' : 'нет'));

        $sent = $this->trySend($bot, $title, $banner->slug, $imageUrl);
        if ($sent) {
            $this->info('Пост отправлен в Telegram.');

            return Command::SUCCESS;
        }

        $this->line('');
        $this->error('Не удалось отправить: с этого сервера нет доступа к Telegram API.');
        return Command::FAILURE;
    }

    private function trySend(TelegramBotService $bot, string $title, string $slug, ?string $imageUrl): bool
    {
        try {
            $bot->broadcastBanner($title, $slug, $imageUrl);

            return true;
        } catch (\Throwable $e) {
            $this->line('  '.$e->getMessage());

            return false;
        }
    }

    private function ensureAbsoluteUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return $url;
        }
        $base = rtrim(config('app.frontend_url') ?? config('app.url') ?? 'https://watchapps.ru', '/');

        return $base.'/'.ltrim($url, '/');
    }
}
