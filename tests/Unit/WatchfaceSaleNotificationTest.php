<?php

namespace Tests\Unit;

use App\Models\WatchfaceSale;
use Carbon\Carbon;
use Tests\TestCase;

class WatchfaceSaleNotificationTest extends TestCase
{
    public function test_resolve_payment_at_from_order_id_timestamp(): void
    {
        $sale = new WatchfaceSale([
            'order_id' => 'wf-553-user-1913-1784110263',
        ]);

        $paymentAt = $sale->resolvePaymentAt();

        $this->assertSame(
            '2026-07-15 13:11:03',
            $paymentAt->timezone(config('app.timezone'))->format('Y-m-d H:i:s')
        );
    }

    public function test_resolve_payment_at_from_order_id_with_ms_and_random_suffix(): void
    {
        // makeWatchfaceOrderId: round(microtime*1000) + random_int(100,999) → 16 цифр
        $sale = new WatchfaceSale([
            'order_id' => 'wf-1283-user-2791-1791466853773396',
        ]);

        $paymentAt = $sale->resolvePaymentAt();

        $this->assertSame(
            '2026-10-08 16:40:53',
            $paymentAt->timezone(config('app.timezone'))->format('Y-m-d H:i:s')
        );
    }

    public function test_resolve_payment_at_falls_back_to_confirmed_at(): void
    {
        $confirmedAt = Carbon::parse('2026-07-14 17:10:00', config('app.timezone'));
        $sale = new WatchfaceSale([
            'order_id' => 'legacy-order',
            'confirmed_at' => $confirmedAt,
        ]);

        $this->assertTrue($sale->resolvePaymentAt()->equalTo($confirmedAt));
    }
}
