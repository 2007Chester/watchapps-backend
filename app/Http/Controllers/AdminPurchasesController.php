<?php

namespace App\Http\Controllers;

use App\Models\BonusLedger;
use App\Models\TinkoffCallback;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceSale;
use App\Services\BonusService;
use App\Services\TinkoffPaymentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AdminPurchasesController extends Controller
{
    public function __construct(
        private TinkoffPaymentService $tinkoffPaymentService,
        private BonusService $bonusService
    ) {}

    public function index(Request $request)
    {
        $platformFee = config('watchapps.platform_fee', 0.30);
        $netFactor = 1 - $platformFee;
        $perPage = min(max((int) $request->query('per_page', 100), 10), 500);
        $page = max((int) $request->query('page', 1), 1);

        // Загружаем только текущую страницу продаж, чтобы не перегружать API.
        $salesPage = WatchfaceSale::with([
            'watchface:id,title,slug,developer_id',
            'watchface.developer:id,name,email,brand_name',
            'user:id,name,email',
            'refundedBy:id,name,email',
        ])
            ->orderByDesc('created_at')
            ->paginate($perPage, ['*'], 'page', $page);

        $sales = $salesPage->getCollection();

        $orderIds = $sales
            ->pluck('order_id')
            ->filter(fn ($value) => is_string($value) && $value !== '')
            ->unique()
            ->values();

        $bonusSpentByOrderId = [];
        if ($orderIds->isNotEmpty()) {
            $bonusSpentByOrderId = BonusLedger::query()
                ->where('operation_type', BonusLedger::OPERATION_SPEND)
                ->whereIn('order_id', $orderIds->all())
                ->selectRaw('order_id, SUM(amount) as spent_points')
                ->groupBy('order_id')
                ->pluck('spent_points', 'order_id')
                ->map(fn ($value) => (int) $value)
                ->all();
        }

        $grouped = [];

        foreach ($sales as $sale) {
            if (! $sale->watchface) {
                continue;
            }

            $monthKey = $sale->created_at?->format('Y-m') ?? 'unknown';
            $monthLabel = $this->formatMonthLabel($sale->created_at);
            // Не резолвим order_id через LIKE в списке (N+1 по tinkoff_callbacks).
            // Подтягивание — только в refund().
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
                $grouped[$monthKey]['total_amount'] += (float) $sale->price;
            }

            $developer = $sale->watchface->developer;

            $grouped[$monthKey]['items'][] = [
                'id' => $sale->id,
                'watchface' => [
                    'id' => $sale->watchface->id,
                    'title' => $sale->watchface->title,
                    'slug' => $sale->watchface->slug,
                ],
                'developer' => $developer ? [
                    'id' => $developer->id,
                    'name' => $developer->brand_name ?? $developer->name,
                    'email' => $developer->email,
                ] : null,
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
                'bonus_spent_points' => $orderId ? (int) ($bonusSpentByOrderId[$orderId] ?? 0) : 0,
                'can_refund' => $orderId !== null && (float) $sale->price > 0 && ! $isRefunded,
                'is_refunded' => $isRefunded,
                'is_admin_grant' => (bool) $sale->is_admin_grant,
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
            'meta' => [
                'current_page' => $salesPage->currentPage(),
                'per_page' => $salesPage->perPage(),
                'total' => $salesPage->total(),
                'last_page' => $salesPage->lastPage(),
            ],
        ]);
    }

    /**
     * Выдать циферблат пользователю в «Мои покупки» (компенсация при сбое оплаты).
     * Не начисляет выручку разработчику (is_admin_grant).
     */
    public function grant(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'watchface_id' => ['required', 'integer', 'exists:watchfaces,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $actor = $request->user();
        $user = User::query()->findOrFail($data['user_id']);
        $watchface = Watchface::query()->findOrFail($data['watchface_id']);

        $existing = WatchfaceSale::active()
            ->where('watchface_id', $watchface->id)
            ->where('user_id', $user->id)
            ->first();

        if ($existing) {
            return response()->json([
                'success' => false,
                'message' => $existing->is_admin_grant
                    ? 'У пользователя уже есть вручную выданный доступ к этому циферблату'
                    : 'У пользователя уже есть активная покупка этого циферблата',
                'already_owned' => true,
                'sale' => [
                    'id' => $existing->id,
                    'is_admin_grant' => (bool) $existing->is_admin_grant,
                    'price' => (float) $existing->price,
                    'created_at' => optional($existing->created_at)?->toIso8601String(),
                ],
            ], 422);
        }

        Log::warning('Admin purchase grant requested', [
            'admin_id' => $actor->id,
            'admin_email' => $actor->email,
            'user_id' => $user->id,
            'user_email' => $user->email,
            'watchface_id' => $watchface->id,
            'watchface_title' => $watchface->title,
            'reason' => $data['reason'],
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $sale = WatchfaceSale::query()->create([
            'watchface_id' => $watchface->id,
            'user_id' => $user->id,
            'developer_id' => $watchface->developer_id,
            'price' => 0,
            'currency' => 'RUB',
            'developer_revenue' => 0,
            'platform_revenue' => 0,
            'platform_fee_percent' => 0,
            'confirmed_at' => now(),
            'is_admin_grant' => true,
            'refund_reason' => 'admin_grant: '.$data['reason'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Циферблат добавлен в «Мои покупки» пользователя',
            'sale' => [
                'id' => $sale->id,
                'watchface_id' => $sale->watchface_id,
                'user_id' => $sale->user_id,
                'is_admin_grant' => true,
                'created_at' => optional($sale->created_at)?->toIso8601String(),
            ],
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ],
            'watchface' => [
                'id' => $watchface->id,
                'title' => $watchface->title,
                'slug' => $watchface->slug,
            ],
        ], 201);
    }

    /**
     * Отозвать вручную выданный доступ (только is_admin_grant).
     */
    public function revokeGrant(Request $request, WatchfaceSale $sale)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $actor = $request->user();

        if (! $sale->is_admin_grant) {
            return response()->json([
                'success' => false,
                'message' => 'Можно отозвать только вручную выданный доступ',
            ], 422);
        }

        if ($sale->refunded_at) {
            return response()->json([
                'success' => false,
                'message' => 'Доступ уже отозван',
            ], 422);
        }

        Log::warning('Admin purchase grant revoked', [
            'sale_id' => $sale->id,
            'admin_id' => $actor->id,
            'admin_email' => $actor->email,
            'user_id' => $sale->user_id,
            'watchface_id' => $sale->watchface_id,
            'reason' => $data['reason'],
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        $sale->forceFill([
            'refunded_at' => now(),
            'refund_reason' => 'admin_grant_revoke: '.$data['reason'],
            'refunded_by_user_id' => $actor->id,
            'refunded_by_ip' => $request->ip(),
            'refunded_by_user_agent' => $request->userAgent(),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => 'Вручную выданный доступ отозван',
            'sale' => [
                'id' => $sale->id,
                'refunded_at' => optional($sale->refunded_at)?->toIso8601String(),
                'refund_reason' => $sale->refund_reason,
            ],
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

        Log::warning('Admin refund requested', [
            'sale_id' => $sale->id,
            'order_id' => $orderId,
            'admin_id' => $actor->id,
            'admin_email' => $actor->email,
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
                    'source' => 'admin_refund',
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
