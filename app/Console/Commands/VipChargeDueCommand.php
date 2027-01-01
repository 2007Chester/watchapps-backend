<?php

namespace App\Console\Commands;

use App\Services\VipSubscriptionService;
use Illuminate\Console\Command;

class VipChargeDueCommand extends Command
{
    protected $signature = 'vip:charge-due';

    protected $description = 'Списание VIP-подписок конструктора (Тинькофф Charge) и истечение отменённых';

    public function handle(VipSubscriptionService $vip): int
    {
        $stats = $vip->processDueCharges();
        $this->info(sprintf(
            'VIP billing: charged=%d expired=%d failed=%d skipped=%d',
            $stats['charged'],
            $stats['expired'],
            $stats['failed'],
            $stats['skipped']
        ));

        return self::SUCCESS;
    }
}
