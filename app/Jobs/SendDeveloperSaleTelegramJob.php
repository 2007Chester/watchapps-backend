<?php

namespace App\Jobs;

use App\Models\WatchfaceSale;
use App\Services\TelegramApiTransport;
use App\Services\TelegramBotService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendDeveloperSaleTelegramJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 60, 120, 300, 600];

    public function __construct(
        private int $saleId
    ) {
        $this->onQueue('watchapps');
    }

    public function handle(TelegramBotService $bot, TelegramApiTransport $transport): void
    {
        $sale = WatchfaceSale::query()->find($this->saleId);
        if (! $sale) {
            return;
        }

        try {
            $sent = $bot->notifyDeveloperSale($sale);
            if (! $sent && ! $sale->fresh()?->developer_notified_at) {
                Log::warning('SendDeveloperSaleTelegramJob: notify skipped or failed without mark', [
                    'sale_id' => $this->saleId,
                ]);
            }
        } catch (\Throwable $e) {
            if ($transport->isConnectionError($e)) {
                Log::warning('SendDeveloperSaleTelegramJob: connection error, will retry', [
                    'sale_id' => $this->saleId,
                    'attempt' => $this->attempts(),
                    'error' => $e->getMessage(),
                ]);
                throw $e;
            }

            Log::error('SendDeveloperSaleTelegramJob: permanent failure', [
                'sale_id' => $this->saleId,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
