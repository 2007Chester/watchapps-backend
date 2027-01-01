<?php

namespace App\Support;

use App\Jobs\SendDeveloperSaleMaxJob;
use App\Jobs\SendDeveloperSaleTelegramJob;
use App\Models\WatchfaceSale;

final class DeveloperSaleTelegramNotifier
{
    public static function dispatchIfNeeded(WatchfaceSale $sale): void
    {
        $sale->refresh();

        if ((float) $sale->price <= 0) {
            return;
        }

        if (! $sale->developer_notified_at) {
            SendDeveloperSaleTelegramJob::dispatch($sale->id);
        }

        if (! $sale->developer_max_notified_at) {
            SendDeveloperSaleMaxJob::dispatch($sale->id);
        }
    }
}
