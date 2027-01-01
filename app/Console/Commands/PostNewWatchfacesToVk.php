<?php

namespace App\Console\Commands;

use App\Models\Watchface;
use App\Services\VkService;
use Illuminate\Console\Command;

class PostNewWatchfacesToVk extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'watchapps:post-new-watchfaces-to-vk 
                            {--limit=1 : Количество новых циферблатов для публикации}
                            {--hours=24 : Период в часах для поиска новых циферблатов}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Публикация новых циферблатов в сообщество ВКонтакте';

    /**
     * Execute the console command.
     */
    public function handle(VkService $vkService): int
    {
        if (! $vkService->isAvailable()) {
            $this->warn('VK API не настроен. Пропускаем публикацию.');

            return Command::SUCCESS;
        }

        $limit = (int) $this->option('limit');
        $hours = (int) $this->option('hours');

        $this->info("Поиск новых циферблатов за последние {$hours} часов...");

        $watchfaces = Watchface::where('is_published', true)
            ->where('created_at', '>=', now()->subHours($hours))
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();

        if ($watchfaces->isEmpty()) {
            $this->info('Новых циферблатов не найдено.');

            return Command::SUCCESS;
        }

        $this->info("Найдено циферблатов: {$watchfaces->count()}");

        foreach ($watchfaces as $watchface) {
            $this->info("Публикация: {$watchface->title}");

            $message = $this->formatMessage($watchface);
            $imagePath = $this->getImagePath($watchface);

            if ($imagePath) {
                $result = $vkService->postWithPhoto($message, $imagePath, true);
            } else {
                $result = $vkService->postToWall($message, [], true);
            }

            if ($result) {
                $this->info("✓ Опубликовано (Post ID: {$result['post_id']})");
            } else {
                $this->error('✗ Ошибка при публикации');
            }

            // Задержка между постами (VK API лимит: 3 запроса/сек)
            sleep(1);
        }

        return Command::SUCCESS;
    }

    /**
     * Форматирование сообщения для поста
     */
    private function formatMessage(Watchface $watchface): string
    {
        $message = "🎨 Новый циферблат: {$watchface->title}\n\n";

        if ($watchface->description) {
            $description = mb_substr($watchface->description, 0, 500);
            $message .= "{$description}\n\n";
        }

        $message .= '💰 Цена: '.($watchface->price > 0 ? "{$watchface->price} ₽" : 'Бесплатно')."\n";

        if ($watchface->developer) {
            $message .= "👤 Разработчик: {$watchface->developer->brand_name}\n";
        }

        $message .= "\n📥 Скачать: https://watchapps.ru/watchface/{$watchface->slug}";

        return $message;
    }

    /**
     * Получение пути к изображению циферблата
     */
    private function getImagePath(Watchface $watchface): ?string
    {
        if (! $watchface->preview_image) {
            return null;
        }

        $path = storage_path("app/public/{$watchface->preview_image}");

        if (file_exists($path)) {
            return $path;
        }

        return null;
    }
}
