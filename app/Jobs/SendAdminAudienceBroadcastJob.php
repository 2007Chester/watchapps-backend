<?php

namespace App\Jobs;

use App\Services\AdminAudienceBroadcastService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendAdminAudienceBroadcastJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(
        public string $audience,
        public string $title,
        public string $body,
        public ?string $url = null,
        public ?string $imageUrl = null,
    ) {
        $this->onQueue('watchapps');
    }

    public function handle(AdminAudienceBroadcastService $service): void
    {
        try {
            $service->send($this->audience, $this->title, $this->body, $this->url, $this->imageUrl);
        } catch (\Throwable $e) {
            Log::error('SendAdminAudienceBroadcastJob failed', [
                'audience' => $this->audience,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
