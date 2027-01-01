<?php

namespace App\Http\Controllers;

use App\Models\TinkoffCallback;
use App\Models\WatchfaceSale;
use App\Services\BonusService;
use App\Services\TinkoffPaymentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeveloperPurchasesController extends Controller
{
    public function __construct(
        private TinkoffPaymentService $tinkoffPaymentService,
        private BonusService $bonusService
    ) {}

    public function index(Request $request)
    {
        $developerId = $request->user()->id;
        $platformFee = config('watchapps.platform_fee', 0.30);
        $netFactor = 1 - $platformFee;

        $sales = WatchfaceSale::withoutAdminGrants()
            ->with(['watchface:id,title,slug,developer_id', 'user:id,name,email', 'refundedBy:id,name,email'])
            ->whereHas('watchface', fn ($q) => $q->where('developer_id', $developerId))
            ->orderByDesc('created_at')
            ->get();

        $grouped = [];

        foreach ($sales as $sale) {
            if (! $sale->watchface) {
                continue;
            }

            $monthKey = $sale->created_at?->format('Y-m') ?? 'unknown';
            $monthLabel = $this->formatMonthLabel($sale->created_at);
            // Не ищем order_id через LIKE по tinkoff_callbacks в списке:
            // у разработчиков с сотнями бесплатных продаж это даёт N+1 и таймаут (HTTP 499).
            // order_id подтягивается только при возврате (refund).
            $orderId = $sale->order_id ?: null;
            $isRefunded = $sale->refunded_at !== null;

            if (! isset($grouped[$monthKey])) {
                $grouped[$monthKey] = [
                    'key' => $monthKey,
                    'label' => $monthLabel,
                    'total_amount' => 0,
                    'currency' => $sale->currency ?? 'RUB',
                    'items' => [],
                ];
            }

            $developerRevenue = $sale->developer_revenue ?? ($sale->price * $netFactor);
            $platformRevenue = $sale->platform_revenue ?? ($sale->price * $platformFee);

            if (! $isRefunded) {
                $grouped[$monthKey]['total_amount'] += (float) $developerRevenue;
            }

            $grouped[$monthKey]['items'][] = [
                'id' => $sale->id,
                'watchface' => [
                    'id' => $sale->watchface->id,
                    'title' => $sale->watchface->title,
                    'slug' => $sale->watchface->slug,
                ],
                'buyer' => [
                    'id' => $sale->user?->id,
                    'name' => $sale->user?->name,
                    'email' => $sale->user?->email,
                ],
                'price' => (float) $sale->price,
                'purchase_price' => (float) $sale->price,
                'developer_revenue' => (float) $developerRevenue,
                'platform_revenue' => (float) $platformRevenue,
                'platform_fee_percent' => $sale->platform_fee_percent ?? $platformFee,
                'currency' => $sale->currency,
                'created_at' => optional($sale->created_at)->toIso8601String(),
                'confirmed_at' => optional($sale->confirmed_at ?? $sale->created_at)->toIso8601String(),
                'order_id' => $orderId,
                'can_refund' => $orderId !== null && (float) $sale->price > 0 && ! $isRefunded,
                'is_refunded' => $isRefunded,
                'refunded_at' => optional($sale->refunded_at)?->toIso8601String(),
                'refund_reason' => $sale->refund_reason,
                'refunded_by' => $sale->refundedBy ? [
                    'id' => $sale->refundedBy->id,
                    'name' => $sale->refundedBy->name,
                    'email' => $sale->refundedBy->email,
                ] : null,
            ];
        }

        $months = collect($grouped)
            ->sortKeysDesc()
            ->map(function ($month) {
                $month['total_amount'] = round($month['total_amount'], 2);

                return $month;
            })
            ->values();

        return response()->json([
            'months' => $months,
        ]);
    }

    public function refund(Request $request, WatchfaceSale $sale)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'confirm' => ['required', 'accepted'],
            'confirm_phrase' => ['required', 'string', 'in:ВОЗВРАТ'],
        ]);

        $actor = $request->user();
        $developerId = $actor->id;

        if (! $sale->watchface || $sale->watchface->developer_id !== $developerId) {
            return response()->json([
                'success' => false,
                'message' => 'Вы не можете управлять этой покупкой',
            ], 403);
        }

        if ($sale->price <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Возврат доступен только для платных покупок',
            ], 422);
        }

        if ($sale->refunded_at) {
            return response()->json([
                'success' => false,
                'message' => 'Возврат уже выполнен',
            ], 422);
        }

        $orderId = $this->ensureSaleOrderId($sale);
        if (! $orderId) {
            return response()->json([
                'success' => false,
                'message' => 'Не удалось определить order_id для этой покупки',
            ], 422);
        }

        $amount = (int) round($sale->price * 100);

        Log::warning('Developer refund requested', [
            'sale_id' => $sale->id,
            'order_id' => $orderId,
            'developer_id' => $developerId,
            'actor_user_id' => $actor->id,
            'actor_email' => $actor->email,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'amount' => $amount,
            'reason' => $data['reason'],
        ]);

        $result = $this->tinkoffPaymentService->refund($orderId, $amount);
        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Не удалось выполнить возврат',
                'details' => $result['details'] ?? null,
                'error_code' => $result['error_code'] ?? null,
            ], $result['code'] ?? 422);
        }

        DB::transaction(function () use ($sale, $orderId, $data, $actor, $request) {
            $lockedSale = WatchfaceSale::query()->whereKey($sale->id)->lockForUpdate()->first();
            if (! $lockedSale || $lockedSale->refunded_at) {
                return;
            }

            $this->bonusService->handleRefund(
                (int) $lockedSale->user_id,
                $orderId,
                sprintf('refund:%s:return_spend', $orderId),
                sprintf('refund:%s:reverse_accrual', $orderId),
                [
                    'source' => 'developer_refund',
                    'reason' => $data['reason'],
                    'sale_id' => (int) $lockedSale->id,
                    'actor_user_id' => (int) $actor->id,
                ]
            );

            $lockedSale->forceFill([
                'refunded_at' => now(),
                'refund_reason' => $data['reason'],
                'refunded_by_user_id' => $actor->id,
                'refunded_by_ip' => $request->ip(),
                'refunded_by_user_agent' => $request->userAgent(),
            ])->save();

            $sale->setRawAttributes($lockedSale->getAttributes(), true);
            $sale->syncOriginal();
        });

        return response()->json([
            'success' => true,
            'message' => 'Возврат выполнен',
            'refund' => $result['data'] ?? null,
            'sale' => [
                'id' => $sale->id,
                'refunded_at' => optional($sale->refunded_at)?->toIso8601String(),
                'refund_reason' => $sale->refund_reason,
                'refunded_by' => [
                    'id' => $actor->id,
                    'name' => $actor->name,
                    'email' => $actor->email,
                ],
            ],
        ]);
    }

    private function ensureSaleOrderId(WatchfaceSale $sale): ?string
    {
        if ($sale->order_id) {
            return $sale->order_id;
        }

        if (! $sale->user_id) {
            return null;
        }

        $pattern = sprintf('wf-%d-user-%d-%%', $sale->watchface_id, $sale->user_id);
        $orderId = TinkoffCallback::where('order_id', 'like', $pattern)
            ->orderByDesc('id')
            ->value('order_id');

        if ($orderId) {
            $sale->order_id = $orderId;
            $sale->save();
        }

        return $orderId;
    }

    private function formatMonthLabel(?Carbon $date): string
    {
        if (! $date) {
            return 'Без даты';
        }

        return $date->copy()
            ->locale(app()->getLocale() ?? 'ru')
            ->translatedFormat('F Y');
    }
}
