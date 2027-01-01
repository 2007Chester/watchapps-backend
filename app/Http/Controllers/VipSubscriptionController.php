<?php

namespace App\Http\Controllers;

use App\Services\VipSubscriptionService;
use Illuminate\Http\Request;

class VipSubscriptionController extends Controller
{
    public function __construct(
        private VipSubscriptionService $vip
    ) {}

    /**
     * GET /vip/subscription
     */
    public function show(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => $this->vip->statusPayload($user),
        ]);
    }

    /**
     * POST /vip/subscribe — Init Recurrent родительского платежа.
     */
    public function subscribe(Request $request)
    {
        // kotlinx.serialization с encodeDefaults=false не шлёт consent:true и plan:"month"
        // (оба — дефолты DTO). Год (plan=year) уходит → старый workaround с filled('plan')
        // чинил только год. На экране VIP согласие уже отмечено чекбоксом перед запросом.
        if (! $request->exists('consent')) {
            $request->merge(['consent' => true]);
        }

        $request->validate([
            'consent' => 'required|accepted',
            'plan' => 'nullable|string|in:month,year,monthly,yearly,annual',
        ], [
            'consent.required' => 'Необходимо согласие с условиями подписки и автопродлением',
            'consent.accepted' => 'Необходимо согласие с условиями подписки и автопродлением',
        ]);

        $plan = $this->vip->normalizePlan($request->input('plan', 'month'));
        $result = $this->vip->startSubscribe($request->user(), $plan);

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Не удалось оформить подписку',
                'details' => $result['details'] ?? null,
                'error_code' => $result['error_code'] ?? null,
            ], $result['code'] ?? 422);
        }

        return response()->json([
            'success' => true,
            'payment_url' => $result['payment_url'] ?? null,
            'order_id' => $result['order_id'] ?? null,
            'plan' => $result['plan'] ?? $plan,
        ]);
    }

    /**
     * POST /vip/cancel — отмена автопродления в конце периода.
     */
    public function cancel(Request $request)
    {
        $result = $this->vip->cancelAtPeriodEnd($request->user());

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Не удалось отменить',
            ], $result['code'] ?? 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'] ?? null,
            'data' => $this->vip->statusPayload($request->user()->fresh()),
        ]);
    }

    /**
     * POST /vip/resume — снять флаг отмены до конца периода.
     */
    public function resume(Request $request)
    {
        $result = $this->vip->resume($request->user());

        if (! $result['success']) {
            return response()->json([
                'success' => false,
                'message' => $result['message'] ?? 'Не удалось возобновить',
            ], $result['code'] ?? 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'] ?? null,
            'data' => $this->vip->statusPayload($request->user()->fresh()),
        ]);
    }
}
