<?php

namespace App\Http\Controllers;

use App\Models\VipSubscription;
use App\Services\VipSubscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminVipSubscriptionsController extends Controller
{
    public function __construct(
        private VipSubscriptionService $vip
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 50), 10), 200);
        $page = max((int) $request->query('page', 1), 1);
        $q = trim((string) $request->query('q', ''));

        $query = VipSubscription::query()
            ->with([
                'user:id,name,email,is_vip,vip_expires_at',
                'refundedBy:id,name,email',
            ])
            ->where(function ($builder) {
                $builder->whereNotNull('parent_order_id')
                    ->orWhereNotNull('last_charge_order_id')
                    ->orWhere('status', '!=', VipSubscription::STATUS_PENDING);
            })
            ->orderByDesc('id');

        if ($q !== '') {
            $query->where(function ($builder) use ($q) {
                $builder->where('parent_order_id', 'like', '%'.$q.'%')
                    ->orWhere('last_charge_order_id', 'like', '%'.$q.'%')
                    ->orWhereHas('user', function ($uq) use ($q) {
                        $uq->where('email', 'like', '%'.$q.'%')
                            ->orWhere('name', 'like', '%'.$q.'%');
                    });
                if (ctype_digit($q)) {
                    $builder->orWhere('id', (int) $q)
                        ->orWhere('user_id', (int) $q);
                }
            });
        }

        $pageResult = $query->paginate($perPage, ['*'], 'page', $page);
        $grouped = [];

        foreach ($pageResult->getCollection() as $sub) {
            /** @var VipSubscription $sub */
            $when = $sub->last_charge_at
                ?? $sub->current_period_start
                ?? $sub->created_at;
            $monthKey = $when?->format('Y-m') ?? 'unknown';
            $monthLabel = $this->formatMonthLabel($when);

            if (! isset($grouped[$monthKey])) {
                $grouped[$monthKey] = [
                    'key' => $monthKey,
                    'label' => $monthLabel,
                    'total_amount' => 0,
                    'currency' => $sub->currency ?: 'RUB',
                    'items' => [],
                ];
            }

            $priceRub = round(((int) $sub->amount_kopecks) / 100, 2);
            $isRefunded = $sub->refunded_at !== null;
            if (! $isRefunded && $priceRub > 0) {
                $grouped[$monthKey]['total_amount'] += $priceRub;
            }

            $orderId = $this->vip->refundableOrderId($sub);
            $canRefund = ! $isRefunded
                && $orderId !== null
                && (int) $sub->amount_kopecks > 0
                && in_array($sub->status, [
                    VipSubscription::STATUS_ACTIVE,
                    VipSubscription::STATUS_CANCELLED,
                    VipSubscription::STATUS_EXPIRED,
                    VipSubscription::STATUS_PAST_DUE,
                ], true);

            $grouped[$monthKey]['items'][] = [
                'id' => $sub->id,
                'status' => $sub->status,
                'plan' => $sub->plan ?: VipSubscription::PLAN_MONTH,
                'plan_label' => ($sub->plan === VipSubscription::PLAN_YEAR) ? 'Год' : 'Месяц',
                'price' => $priceRub,
                'currency' => $sub->currency ?: 'RUB',
                'buyer' => [
                    'id' => $sub->user?->id,
                    'name' => $sub->user?->name,
                    'email' => $sub->user?->email,
                    'is_vip' => $sub->user ? $sub->user->isVip() : false,
                    'vip_expires_at' => optional($sub->user?->vip_expires_at)->toIso8601String(),
                ],
                'parent_order_id' => $sub->parent_order_id,
                'last_charge_order_id' => $sub->last_charge_order_id,
                'refund_order_id' => $orderId,
                'current_period_start' => optional($sub->current_period_start)->toIso8601String(),
                'current_period_end' => optional($sub->current_period_end)->toIso8601String(),
                'last_charge_at' => optional($sub->last_charge_at)->toIso8601String(),
                'cancel_at_period_end' => (bool) $sub->cancel_at_period_end,
                'cancelled_at' => optional($sub->cancelled_at)->toIso8601String(),
                'will_auto_renew' => $sub->willAutoRenew(),
                'auto_renewal_label' => $sub->autoRenewalAdminLabel(),
                'created_at' => optional($sub->created_at)->toIso8601String(),
                'can_refund' => $canRefund,
                'is_refunded' => $isRefunded,
                'refunded_at' => optional($sub->refunded_at)->toIso8601String(),
                'refund_reason' => $sub->refund_reason,
                'refunded_order_id' => $sub->refunded_order_id,
                'refunded_by' => $sub->refundedBy ? [
                    'id' => $sub->refundedBy->id,
                    'name' => $sub->refundedBy->name,
                    'email' => $sub->refundedBy->email,
                ] : null,
            ];
        }

        $months = array_values($grouped);
        usort($months, fn ($a, $b) => strcmp($b['key'], $a['key']));

        return response()->json([
            'months' => $months,
            'meta' => [
                'current_page' => $pageResult->currentPage(),
                'per_page' => $pageResult->perPage(),
                'total' => $pageResult->total(),
                'last_page' => $pageResult->lastPage(),
            ],
        ]);
    }

    public function refund(Request $request, VipSubscription $vipSubscription): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'confirm' => ['required', 'accepted'],
            'confirm_phrase' => ['required', 'string', 'in:ВОЗВРАТ'],
        ]);

        $actor = $request->user();
        $result = $this->vip->adminRefund(
            $vipSubscription,
            $actor,
            $data['reason'],
            $request->ip(),
            $request->userAgent()
        );

        if (! ($result['success'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Не удалось выполнить возврат',
                'details' => $result['details'] ?? null,
                'error_code' => $result['error_code'] ?? null,
            ], $result['code'] ?? 422);
        }

        /** @var VipSubscription $sub */
        $sub = $result['subscription'];
        $sub->load(['user:id,name,email,is_vip,vip_expires_at', 'refundedBy:id,name,email']);

        return response()->json([
            'success' => true,
            'message' => $result['message'] ?? 'Возврат выполнен',
            'refund' => $result['data'] ?? null,
            'subscription' => [
                'id' => $sub->id,
                'status' => $sub->status,
                'refunded_at' => optional($sub->refunded_at)->toIso8601String(),
                'refund_reason' => $sub->refund_reason,
                'refunded_order_id' => $sub->refunded_order_id,
                'buyer' => [
                    'id' => $sub->user?->id,
                    'is_vip' => $sub->user ? $sub->user->isVip() : false,
                    'vip_expires_at' => optional($sub->user?->vip_expires_at)->toIso8601String(),
                ],
                'refunded_by' => $sub->refundedBy ? [
                    'id' => $sub->refundedBy->id,
                    'name' => $sub->refundedBy->name,
                    'email' => $sub->refundedBy->email,
                ] : null,
            ],
        ]);
    }

    private function formatMonthLabel(?\Carbon\Carbon $date): string
    {
        if (! $date) {
            return 'Без даты';
        }
        $months = [
            1 => 'Январь', 2 => 'Февраль', 3 => 'Март', 4 => 'Апрель',
            5 => 'Май', 6 => 'Июнь', 7 => 'Июль', 8 => 'Август',
            9 => 'Сентябрь', 10 => 'Октябрь', 11 => 'Ноябрь', 12 => 'Декабрь',
        ];

        return ($months[(int) $date->format('n')] ?? $date->format('m')).' '.$date->format('Y');
    }
}
