<?php

namespace App\Http\Controllers;

use App\Mail\DeveloperRevenuePayoutNotification;
use App\Models\DeveloperOfferAcceptance;
use App\Models\DeveloperOfferDocument;
use App\Models\DeveloperRevenuePayout;
use App\Models\User;
use App\Models\UserDevice;
use App\Models\UserRole;
use App\Models\WatchfaceSale;
use App\Services\InAppNotificationService;
use App\Services\MaxBotService;
use App\Services\NotificationService;
use App\Services\PushNotificationService;
use App\Services\TelegramBotService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class AdminDeveloperController extends Controller
{
    public function __construct(private NotificationService $notificationService) {}

    public function index(Request $request)
    {
        $perPage = min($request->integer('per_page', 20), 100);

        $query = User::query()
            ->whereHas('roles', fn ($q) => $q->where('role', 'developer'))
            ->withCount('watchfaces')
            ->withCount([
                'watchfaces as published_watchfaces_count' => function ($q) {
                    $q->where('status', 'published')->whereNull('banned_at');
                },
                'watchfaces as banned_watchfaces_count' => function ($q) {
                    $q->whereNotNull('banned_at');
                },
            ]);

        if ($search = trim((string) $request->query('q', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('brand_name', 'like', "%{$search}%");
            });
        }

        if ($status = $request->query('status')) {
            if ($status === 'banned') {
                $query->whereNotNull('developer_banned_at');
            } elseif ($status === 'verified') {
                $query->where('developer_verified_by_admin', true)
                    ->whereNull('developer_banned_at');
            } elseif ($status === 'pending') {
                $query->where('developer_request_status', 'pending')
                    ->whereNull('developer_banned_at');
            } elseif ($status === 'rejected') {
                $query->where('developer_request_status', 'rejected')
                    ->whereNull('developer_banned_at');
            }
        }

        $developers = $query->orderByDesc('created_at')->paginate($perPage);
        $activeOffer = $this->getActiveOfferDocument();
        $acceptanceMap = [];
        if ($activeOffer && $developers->getCollection()->isNotEmpty()) {
            $acceptanceRows = DeveloperOfferAcceptance::query()
                ->where('developer_offer_document_id', $activeOffer->id)
                ->whereIn('user_id', $developers->getCollection()->pluck('id'))
                ->get(['user_id', 'accepted_at']);
            foreach ($acceptanceRows as $row) {
                $acceptanceMap[(int) $row->user_id] = optional($row->accepted_at)->toIso8601String();
            }
        }
        $developers->getCollection()->transform(fn (User $developer) => $this->transformDeveloper($developer, $activeOffer, $acceptanceMap[(int) $developer->id] ?? null));

        return response()->json([
            'data' => $developers->items(),
            'meta' => [
                'current_page' => $developers->currentPage(),
                'per_page' => $developers->perPage(),
                'total' => $developers->total(),
                'last_page' => $developers->lastPage(),
            ],
        ]);
    }

    public function payouts()
    {
        $currentMonth = now()->startOfMonth();
        $monthExpr = $this->revenueMonthExpression();
        $platformFee = max(0.0, min(1.0, (float) config('watchapps.platform_fee', 0.30)));

        $revenue = WatchfaceSale::active()->withoutAdminGrants()
            ->where('created_at', '<', $currentMonth)
            ->select('developer_id')
            ->selectRaw("{$monthExpr} as month_key")
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as developer_revenue', [1 - $platformFee])
            ->groupBy('developer_id', 'month_key');

        $unpaid = DB::query()->fromSub($revenue, 'revenue')
            ->leftJoin('developer_revenue_payouts as payouts', function ($join) {
                $join->on('payouts.developer_id', '=', 'revenue.developer_id')
                    ->on('payouts.month_key', '=', 'revenue.month_key');
            })
            ->whereNull('payouts.id')
            ->where('revenue.developer_revenue', '<>', 0)
            ->orderBy('revenue.month_key')
            ->get(['revenue.developer_id', 'revenue.month_key', 'revenue.developer_revenue'])
            ->groupBy('developer_id')
            ->filter(fn (Collection $months) => $months->sum('developer_revenue') > 0);

        $rows = User::query()
            ->whereHas('roles', fn ($query) => $query->where('role', 'developer'))
            ->whereIntegerInRaw('id', $unpaid->keys())
            ->orderByRaw('COALESCE(brand_name, name)')
            ->orderBy('id')
            ->get(['id', 'brand_name', 'name', 'payment_details', 'payment_approved_by_admin'])
            ->map(fn (User $developer) => [
                'id' => $developer->id,
                'brand' => $developer->brand_name ?: $developer->name,
                'card_number' => $developer->payment_details['card_number'] ?? null,
                'bank_name' => $developer->payment_details['bank_name'] ?? null,
                'payment_approved' => (bool) $developer->payment_approved_by_admin,
                'developer_revenue' => (float) $unpaid[$developer->id]->sum('developer_revenue'),
                'month_keys' => $unpaid[$developer->id]->pluck('month_key'),
            ]);

        return response()->json(['data' => $rows])
            ->header('Cache-Control', 'private, no-store');
    }

    public function verify($id)
    {
        $developer = $this->findDeveloper($id);

        if (! UserRole::where('user_id', $developer->id)->where('role', 'user')->exists()) {
            UserRole::create([
                'user_id' => $developer->id,
                'role' => 'user',
            ]);
        }

        $developer->forceFill([
            'developer_verified_by_admin' => true,
            'developer_request_status' => 'approved',
            'developer_request_rejected_at' => null,
            'developer_request_next_available_at' => null,
            'developer_banned_at' => null,
            'developer_ban_reason' => null,
        ])->save();

        $developer->loadCount([
            'watchfaces',
            'watchfaces as published_watchfaces_count' => function ($q) {
                $q->where('status', 'published')->whereNull('banned_at');
            },
            'watchfaces as banned_watchfaces_count' => function ($q) {
                $q->whereNotNull('banned_at');
            },
        ]);

        $this->notificationService->notifyDeveloperApproved($developer);

        return response()->json([
            'success' => true,
            'developer' => $this->transformDeveloper($developer),
        ]);
    }

    public function reject(Request $request, $id)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'min:5'],
        ]);

        $developer = $this->findDeveloper($id);
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            $reason = 'К сожалению, на данный момент мы не можем одобрить вашу заявку на создание аккаунта разработчика. Приносим извинения за доставленные неудобства.';
        }

        $developer->forceFill([
            'developer_verified_by_admin' => false,
            'developer_request_status' => 'rejected',
            'developer_request_rejected_at' => now(),
            'developer_request_next_available_at' => now()->addMonth(),
        ])->save();

        $this->notificationService->notifyDeveloperRejected($developer, $reason);

        return response()->json([
            'success' => true,
            'developer' => $this->transformDeveloper($developer),
        ]);
    }

    public function resetRequestCooldown($id)
    {
        $developer = $this->findDeveloper($id);

        $developer->forceFill([
            'developer_request_next_available_at' => null,
        ])->save();

        return response()->json([
            'success' => true,
            'developer' => $this->transformDeveloper($developer),
        ]);
    }

    public function show(Request $request, $id)
    {
        $developer = $this->findDeveloper($id);
        $developer->load(['logo', 'contract']);
        $developer->loadCount([
            'watchfaces',
            'watchfaces as published_watchfaces_count' => function ($q) {
                $q->where('status', 'published')->whereNull('banned_at');
            },
            'watchfaces as banned_watchfaces_count' => function ($q) {
                $q->whereNotNull('banned_at');
            },
        ]);

        $monthParam = trim((string) $request->query('month', ''));
        $monthStart = null;
        $monthEnd = null;
        if ($monthParam && $monthParam !== 'all' && preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
            $monthStart = \Carbon\Carbon::createFromFormat('Y-m', $monthParam, config('app.timezone'))->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
        } elseif ($monthParam !== 'all') {
            $monthStart = now()->startOfMonth();
            $monthEnd = $monthStart->copy()->endOfMonth();
        }

        $watchfacesQuery = $developer->watchfaces()
            ->withSum([
                'sales as revenue_period' => function ($q) use ($monthStart, $monthEnd) {
                    $q->withoutAdminGrants()
                        ->whereNotNull('confirmed_at')
                        ->whereNull('refunded_at');
                    if ($monthStart && $monthEnd) {
                        $q->whereBetween('confirmed_at', [$monthStart, $monthEnd]);
                    }
                },
            ], 'developer_revenue');

        $sort = (string) $request->query('sort', 'created_at');
        $direction = strtolower((string) $request->query('direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        if ($sort === 'revenue') {
            $watchfacesQuery->orderBy('revenue_period', $direction);
        } elseif ($sort === 'title') {
            $watchfacesQuery->orderBy('title', $direction);
        } else {
            $watchfacesQuery->orderBy('created_at', $direction);
        }

        $watchfacesQuery->orderByDesc('created_at');

        $recentWatchfaces = $watchfacesQuery->get([
            'id',
            'title',
            'slug',
            'status',
            'price',
            'is_free',
            'created_at',
            'updated_at',
        ]);

        return response()->json([
            'developer' => $this->transformDeveloperDetail($developer, $recentWatchfaces),
        ]);
    }

    public function ban(Request $request, $id)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5'],
        ]);

        $developer = $this->findDeveloper($id);
        $developer->forceFill([
            'developer_banned_at' => now(),
            'developer_ban_reason' => $data['reason'],
            'developer_verified_by_admin' => false,
        ])->save();

        $developer->watchfaces()->update([
            'banned_at' => now(),
            'banned_reason' => $data['reason'],
        ]);

        $developer->watchfaces()
            ->where('status', 'published')
            ->update(['status' => 'hidden']);

        $developer->loadCount([
            'watchfaces',
            'watchfaces as published_watchfaces_count' => function ($q) {
                $q->where('status', 'published')->whereNull('banned_at');
            },
            'watchfaces as banned_watchfaces_count' => function ($q) {
                $q->whereNotNull('banned_at');
            },
        ]);

        $this->notificationService->notifyDeveloperModeration($developer, 'banned', $data['reason']);

        return response()->json([
            'success' => true,
            'developer' => $this->transformDeveloper($developer),
        ]);
    }

    public function deleteForDeveloper($id)
    {
        $developer = $this->findDeveloper($id);
        $reason = 'Разработчик удален администратором.';
        $deletedEmail = '_deleted_'.$developer->email;

        DB::transaction(function () use ($developer, $reason, $deletedEmail) {
            $developer->forceFill([
                'email' => $deletedEmail,
                'email_verified_at' => null,
                'developer_banned_at' => now(),
                'developer_ban_reason' => $reason,
                'developer_verified_by_admin' => false,
                'banned_at' => now(),
                'ban_reason' => 'Аккаунт разработчика удален администратором.',
            ])->save();

            $developer->watchfaces()->update([
                'status' => 'hidden',
                'banned_at' => now(),
                'banned_reason' => $reason,
            ]);
        });

        $developer->loadCount([
            'watchfaces',
            'watchfaces as published_watchfaces_count' => function ($q) {
                $q->where('status', 'published')->whereNull('banned_at');
            },
            'watchfaces as banned_watchfaces_count' => function ($q) {
                $q->whereNotNull('banned_at');
            },
        ]);

        $this->notificationService->notifyDeveloperModeration($developer, 'banned', $reason);

        return response()->json([
            'success' => true,
            'developer' => $this->transformDeveloper($developer),
        ]);
    }

    public function destroy($id)
    {
        $developer = $this->findDeveloper($id);
        $developer->delete();

        return response()->json([
            'success' => true,
        ]);
    }

    public function unban($id)
    {
        $developer = $this->findDeveloper($id);
        $developer->forceFill([
            'developer_banned_at' => null,
            'developer_ban_reason' => null,
        ])->save();

        $developer->watchfaces()->update([
            'banned_at' => null,
            'banned_reason' => null,
        ]);

        $developer->loadCount([
            'watchfaces',
            'watchfaces as published_watchfaces_count' => function ($q) {
                $q->where('status', 'published')->whereNull('banned_at');
            },
            'watchfaces as banned_watchfaces_count' => function ($q) {
                $q->whereNotNull('banned_at');
            },
        ]);

        $this->notificationService->notifyDeveloperModeration($developer, 'unbanned');

        return response()->json([
            'success' => true,
            'developer' => $this->transformDeveloper($developer),
        ]);
    }

    /**
     * Сообщение разработчику: in-app (колокольчик) + FCM-push.
     */
    public function sendMessage(
        Request $request,
        $id,
        InAppNotificationService $inbox,
        PushNotificationService $pushService
    ) {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $developer = $this->findDeveloper($id);
        $data = ['type' => 'admin_message'];

        $notification = $inbox->notify(
            $developer->id,
            'admin_message',
            $validated['title'],
            $validated['body'],
            $data
        );

        $tokens = UserDevice::query()
            ->where('user_id', $developer->id)
            ->whereNotNull('push_token')
            ->pluck('push_token')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($tokens !== []) {
            try {
                $pushService->send(
                    $tokens,
                    $validated['title'],
                    $validated['body'],
                    null,
                    $data
                );
            } catch (\Throwable $e) {
                Log::warning('Admin developer message push failed', [
                    'developer_id' => $developer->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'notification_id' => $notification?->id,
            'push_tokens' => count($tokens),
        ]);
    }

    public function approvePayment($id)
    {
        $developer = $this->findDeveloper($id);

        if (! $developer->payment_sent_for_approval) {
            return response()->json([
                'message' => 'Платежная информация еще не отправлена на подтверждение.',
            ], 422);
        }

        $developer->forceFill([
            'payment_approved_by_admin' => true,
        ])->save();

        $developer->loadCount([
            'watchfaces',
            'watchfaces as published_watchfaces_count' => function ($q) {
                $q->where('status', 'published')->whereNull('banned_at');
            },
            'watchfaces as banned_watchfaces_count' => function ($q) {
                $q->whereNotNull('banned_at');
            },
        ]);

        $this->notificationService->notifyDeveloperPaymentApproved($developer);

        return response()->json([
            'success' => true,
            'developer' => $this->transformDeveloper($developer),
        ]);
    }

    public function markRevenuePaid(Request $request, $id)
    {
        $data = $request->validate([
            'month_key' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        $developer = $this->findDeveloper($id);

        $this->recordRevenuePayouts($developer, [$data['month_key']], $request->user()?->id);

        $paidMonths = DeveloperRevenuePayout::where('developer_id', $developer->id)
            ->orderBy('month_key')
            ->pluck('month_key')
            ->values();

        return response()->json([
            'success' => true,
            'paid_months' => $paidMonths,
        ]);
    }

    public function markUnpaidRevenuePaid(Request $request, $id)
    {
        $currentMonth = now()->format('Y-m');
        $data = $request->validate([
            'month_keys' => ['required', 'array'],
            'month_keys.*' => ['required', 'string', 'distinct', 'date_format:Y-m', "before:{$currentMonth}"],
        ]);

        $developer = $this->findDeveloper($id);
        $months = $data['month_keys'];
        sort($months);

        $this->recordRevenuePayouts($developer, $months, $request->user()?->id);

        return response()->json(['success' => true]);
    }

    private function recordRevenuePayouts(User $developer, array $months, ?int $adminId): void
    {
        $newMonths = DB::transaction(function () use ($developer, $months, $adminId) {
            $newMonths = [];
            $paidAt = now();

            foreach ($months as $monthKey) {
                $payout = DeveloperRevenuePayout::firstOrCreate(
                    ['developer_id' => $developer->id, 'month_key' => $monthKey],
                    ['paid_at' => $paidAt, 'paid_by_admin_id' => $adminId],
                );

                if ($payout->wasRecentlyCreated) {
                    $newMonths[] = $monthKey;
                }
            }

            return $newMonths;
        }, 3);

        foreach ($newMonths as $monthKey) {
            $this->notifyRevenuePaid($developer, $monthKey);
        }
    }

    private function notifyRevenuePaid(User $developer, string $monthKey): void
    {
        if (filter_var($developer->email, FILTER_VALIDATE_EMAIL)) {
            try {
                Mail::to($developer->email)->send(
                    new DeveloperRevenuePayoutNotification($developer, $monthKey)
                );
            } catch (\Throwable $e) {
                Log::warning('Не удалось отправить письмо о выплате дохода разработчику', [
                    'developer_id' => $developer->id,
                    'month_key' => $monthKey,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        try {
            app(TelegramBotService::class)->notifyDeveloperRevenuePayout($developer, $monthKey);
        } catch (\Throwable $e) {
            Log::warning('Не удалось отправить уведомление о выплате в Telegram', [
                'developer_id' => $developer->id,
                'month_key' => $monthKey,
                'message' => $e->getMessage(),
            ]);
        }

        try {
            (new MaxBotService('', 'sales'))->notifyDeveloperRevenuePayout($developer, $monthKey);
        } catch (\Throwable $e) {
            Log::warning('Не удалось отправить уведомление о выплате в MAX', [
                'developer_id' => $developer->id,
                'month_key' => $monthKey,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function revenueMonthExpression(): string
    {
        return DB::getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', created_at)"
            : "DATE_FORMAT(created_at, '%Y-%m')";
    }

    private function findDeveloper($id): User
    {
        return User::where('id', $id)
            ->whereHas('roles', fn ($q) => $q->where('role', 'developer'))
            ->firstOrFail();
    }

    private function transformDeveloper(User $developer, ?DeveloperOfferDocument $activeOffer = null, ?string $acceptedAtIso = null): array
    {
        $offerAcceptedCurrent = $activeOffer ? ($acceptedAtIso !== null) : true;

        return [
            'id' => $developer->id,
            'name' => $developer->name,
            'email' => $developer->email,
            'contact_email' => $developer->contact_email,
            'telegram_username' => $developer->telegram_username,
            'country_code' => $developer->country_code,
            'brand_name' => $developer->brand_name,
            'portfolio_url' => $developer->portfolio_url,
            'created_at' => optional($developer->created_at)?->toIso8601String(),
            'verified' => (bool) $developer->developer_verified_by_admin,
            'developer_request_status' => $developer->developer_request_status,
            'developer_request_submitted_at' => optional($developer->developer_request_submitted_at)?->toIso8601String(),
            'developer_request_rejected_at' => optional($developer->developer_request_rejected_at)?->toIso8601String(),
            'developer_request_next_available_at' => optional($developer->developer_request_next_available_at)?->toIso8601String(),
            'banned_at' => optional($developer->developer_banned_at)?->toIso8601String(),
            'ban_reason' => $developer->developer_ban_reason,
            'payment_sent_for_approval' => (bool) $developer->payment_sent_for_approval,
            'payment_approved' => (bool) $developer->payment_approved_by_admin,
            'offer_required_version' => $activeOffer?->version,
            'offer_accepted_current' => $offerAcceptedCurrent,
            'offer_accepted_at' => $acceptedAtIso,
            'watchfaces' => [
                'total' => (int) ($developer->watchfaces_count ?? 0),
                'published' => (int) ($developer->published_watchfaces_count ?? 0),
                'banned' => (int) ($developer->banned_watchfaces_count ?? 0),
            ],
        ];
    }

    private function transformDeveloperDetail(User $developer, Collection $recentWatchfaces): array
    {
        $activeOffer = $this->getActiveOfferDocument();
        $acceptedAtIso = null;
        if ($activeOffer) {
            $accept = DeveloperOfferAcceptance::query()
                ->where('user_id', $developer->id)
                ->where('developer_offer_document_id', $activeOffer->id)
                ->first();
            $acceptedAtIso = $accept ? optional($accept->accepted_at)->toIso8601String() : null;
        }
        $base = $this->transformDeveloper($developer, $activeOffer, $acceptedAtIso);

        $platformFee = (float) config('watchapps.platform_fee', 0.30);
        $platformFee = max(0.0, min(1.0, $platformFee));
        $netFactor = 1 - $platformFee;
        $monthExpr = $this->revenueMonthExpression();

        $paidMonths = DeveloperRevenuePayout::where('developer_id', $developer->id)
            ->orderBy('month_key')
            ->pluck('month_key')
            ->values();

        $monthlyRevenue = WatchfaceSale::active()->withoutAdminGrants()
            ->where('developer_id', $developer->id)
            ->selectRaw("{$monthExpr} as month_key")
            ->selectRaw('SUM(price) as gross_revenue')
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as developer_revenue', [$netFactor])
            ->selectRaw('SUM(COALESCE(platform_revenue, price * ?)) as platform_revenue', [$platformFee])
            ->selectRaw('SUM(CASE WHEN restored_at IS NOT NULL THEN COALESCE(developer_revenue, price * ?) ELSE 0 END) as restored_developer_revenue', [$netFactor])
            ->selectRaw('SUM(CASE WHEN restored_at IS NOT NULL THEN price ELSE 0 END) as restored_gross_revenue')
            ->selectRaw('SUM(CASE WHEN restored_at IS NOT NULL THEN 1 ELSE 0 END) as restored_sales_count')
            ->groupBy('month_key')
            ->orderByDesc('month_key')
            ->get()
            ->map(function ($row) use ($paidMonths) {
                $restoredDeveloperRevenue = (float) ($row->restored_developer_revenue ?? 0);
                $restoredSalesCount = (int) ($row->restored_sales_count ?? 0);

                return [
                    'month_key' => $row->month_key,
                    'gross_revenue' => (float) ($row->gross_revenue ?? 0),
                    'developer_revenue' => (float) ($row->developer_revenue ?? 0),
                    'platform_revenue' => (float) ($row->platform_revenue ?? 0),
                    'restored_gross_revenue' => (float) ($row->restored_gross_revenue ?? 0),
                    'restored_developer_revenue' => $restoredDeveloperRevenue,
                    'restored_sales_count' => $restoredSalesCount,
                    'payout_needs_review' => $paidMonths->contains($row->month_key)
                        && $restoredSalesCount > 0,
                    'currency' => 'RUB',
                ];
            })
            ->values();

        $totalRevenue = WatchfaceSale::active()->withoutAdminGrants()
            ->where('developer_id', $developer->id)
            ->selectRaw('SUM(price) as gross_revenue')
            ->selectRaw('SUM(COALESCE(developer_revenue, price * ?)) as developer_revenue', [$netFactor])
            ->selectRaw('SUM(COALESCE(platform_revenue, price * ?)) as platform_revenue', [$platformFee])
            ->selectRaw('SUM(CASE WHEN restored_at IS NOT NULL THEN COALESCE(developer_revenue, price * ?) ELSE 0 END) as restored_developer_revenue', [$netFactor])
            ->selectRaw('SUM(CASE WHEN restored_at IS NOT NULL THEN 1 ELSE 0 END) as restored_sales_count')
            ->first();

        $base['watchfaces']['recent'] = $recentWatchfaces->map(function ($watchface) {
            return [
                'id' => $watchface->id,
                'title' => $watchface->title,
                'slug' => $watchface->slug,
                'status' => $watchface->status,
                'price' => (int) $watchface->price,
                'is_free' => (bool) $watchface->is_free,
                'revenue_period' => (float) ($watchface->revenue_period ?? 0),
                'created_at' => optional($watchface->created_at)?->toIso8601String(),
                'updated_at' => optional($watchface->updated_at)?->toIso8601String(),
            ];
        })->toArray();

        return array_merge($base, [
            'contact_email' => $developer->contact_email,
            'telegram_username' => $developer->telegram_username,
            'brand_name' => $developer->brand_name,
            'logo_url' => $developer->logo ? $this->getFileUrl($developer->logo->filename) : null,
            'onboarding_completed' => (bool) $developer->onboarding_completed,
            'email_verified' => (bool) $developer->email_verified_at,
            'developer_request_status' => $developer->developer_request_status,
            'developer_request_submitted_at' => optional($developer->developer_request_submitted_at)?->toIso8601String(),
            'developer_request_rejected_at' => optional($developer->developer_request_rejected_at)?->toIso8601String(),
            'developer_request_next_available_at' => optional($developer->developer_request_next_available_at)?->toIso8601String(),
            'notification_subscription_method' => $developer->notification_subscription_method,
            'created_at' => optional($developer->created_at)?->toIso8601String(),
            'updated_at' => optional($developer->updated_at)?->toIso8601String(),
            'payment_details' => $developer->payment_details,
            'contract' => [
                'upload_id' => $developer->contract_upload_id,
                'url' => $developer->contract ? $this->getFileUrl($developer->contract->filename) : null,
            ],
            'revenue' => [
                'monthly' => $monthlyRevenue,
                'paid_months' => $paidMonths,
                'totals' => [
                    'gross_revenue' => (float) ($totalRevenue?->gross_revenue ?? 0),
                    'developer_revenue' => (float) ($totalRevenue?->developer_revenue ?? 0),
                    'platform_revenue' => (float) ($totalRevenue?->platform_revenue ?? 0),
                    'restored_developer_revenue' => (float) ($totalRevenue?->restored_developer_revenue ?? 0),
                    'restored_sales_count' => (int) ($totalRevenue?->restored_sales_count ?? 0),
                    'currency' => 'RUB',
                ],
            ],
            'watchfaces' => $base['watchfaces'],
        ]);
    }

    private function getActiveOfferDocument(): ?DeveloperOfferDocument
    {
        return DeveloperOfferDocument::query()
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();
    }

    private function getFileUrl(string $filename): string
    {
        $request = request();

        $host = $request->header('X-Forwarded-Host')
            ?: $request->header('Host')
            ?: $request->getHost();

        $origin = $request->header('Origin') ?: $request->header('Referer');
        if ($origin) {
            $parsed = parse_url($origin);
            if (isset($parsed['host'])) {
                $host = $parsed['host'];
            }
        }

        $protocol = 'https';
        if ($request->header('X-Forwarded-Proto') === 'https' ||
            $request->isSecure() ||
            str_contains($host, 'watchapps.ru')) {
            $protocol = 'https';
        } elseif ($request->header('X-Forwarded-Proto') === 'http') {
            $protocol = 'http';
        }

        if (str_contains($host, 'dev.watchapps.ru')) {
            $baseUrl = 'https://dev.watchapps.ru';
        } elseif (str_contains($host, 'watchapps.ru')) {
            $baseUrl = 'https://watchapps.ru';
        } else {
            $port = $request->getPort();
            $baseUrl = $protocol.'://'.$host.($port && $port !== 80 && $port !== 443 ? ':'.$port : '');
        }

        return $baseUrl.'/storage/uploads/'.$filename;
    }
}
