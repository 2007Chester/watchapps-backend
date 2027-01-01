<?php

namespace App\Console\Commands;

use App\Services\VkService;
use Illuminate\Console\Command;

class PostToVk extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'watchapps:post-to-vk 
                            {message : Текст поста}
                            {--photo= : Путь к изображению}
                            {--from-group : Публиковать от имени группы}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Публикация поста в сообщество ВКонтакте';

    /**
     * Execute the console command.
     */
    public function handle(VkService $vkService): int
    {
        if (! $vkService->isAvailable()) {
            $this->error('VK API не настроен. Проверьте VK_ACCESS_TOKEN и VK_GROUP_ID в .env');

            return Command::FAILURE;
        }

        $message = $this->argument('message');
        $photoPath = $this->option('photo');
        $fromGroup = $this->option('from-group');

        $this->info('Публикация поста в ВК...');

        if ($photoPath) {
            $result = $vkService->postWithPhoto($message, $photoPath, $fromGroup);
        } else {
            $result = $vkService->postToWall($message, [], $fromGroup);
        }

        if ($result) {
            $this->info('Пост успешно опубликован!');
            $this->info("Post ID: {$result['post_id']}");

            return Command::SUCCESS;
        } else {
            $this->error('Ошибка при публикации поста. Проверьте логи.');

            return Command::FAILURE;
        }
    }
}
