<?php

namespace App\Console\Commands;

use App\Services\BestWatchfaceBroadcastService;
use Illuminate\Console\Command;

class SendWeeklyBestWatchfaceNotifications extends Command
{
    protected $signature = 'watchapps:send-weekly-best-watchface
                            {--force : Отправить повторно, даже если рассылка за эту неделю уже была}';

    protected $description = 'Рассылка push и email о лучшем циферблате недели';

    public function __construct(private BestWatchfaceBroadcastService $broadcastService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $force = (bool) $this->option('force');
        $result = $this->broadcastService->sendWeekly($force);

        if ($result['already_sent'] ?? false) {
            $this->info($result['message']);

            return self::SUCCESS;
        }

        if (! ($result['success'] ?? false)) {
            $this->error($result['message'] ?? 'Рассылка не выполнена.');
            if (isset($result['watchface']['title'])) {
                $this->line('Циферблат: «'.$result['watchface']['title'].'»');
            }

            return self::FAILURE;
        }

        $watchface = $result['watchface'];
        $stats = $result['stats'];
        $this->info(sprintf(
            'Лучший циферблат: #%d «%s», период: %s',
            $watchface['id'],
            $watchface['title'],
            $result['period_label']
        ));
        $this->info(sprintf(
            'Готово: email — %d, push-токенов — %d, Telegram — %s, MAX — %s, ошибок — %d',
            $stats['email_sent'],
            $stats['push_tokens'],
            ($stats['telegram_sent'] ?? false) ? 'да' : 'нет',
            ($stats['max_sent'] ?? false) ? 'да' : 'нет',
            $stats['errors']
        ));

        return self::SUCCESS;
    }
}
