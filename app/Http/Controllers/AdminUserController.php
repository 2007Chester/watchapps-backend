<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\UserRole;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class AdminUserController extends Controller
{
    public function __construct(private NotificationService $notificationService) {}

    public function index(Request $request)
    {
        $perPage = 50;
        $query = User::query()
            ->with('roles')
            ->leftJoin('user_bonus_balance as ubb', 'ubb.user_id', '=', 'users.id')
            ->select('users.*')
            ->selectRaw('COALESCE(ubb.available_balance, 0) as bonus_balance');

        $search = trim((string) $request->get('q', ''));
        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                if (ctype_digit($search)) {
                    $builder->orWhere('users.id', (int) $search);
                }

                $like = '%'.str_replace('%', '\\%', $search).'%';
                $builder->orWhere('users.name', 'like', $like)
                    ->orWhere('users.email', 'like', $like)
                    ->orWhere('users.contact_email', 'like', $like)
                    ->orWhere('users.telegram_username', 'like', $like)
                    ->orWhere('users.brand_name', 'like', $like);
            });
        }

        $role = $request->get('role');
        if (in_array($role, ['user', 'developer', 'admin', 'blogger'], true)) {
            $query->whereHas('roles', fn ($roles) => $roles->where('role', $role));
        }

        $verified = $request->get('verified');
        if ($verified === 'yes') {
            $query->whereNotNull('email_verified_at');
        } elseif ($verified === 'no') {
            $query->whereNull('email_verified_at');
        }

        $sort = (string) $request->get('sort', 'id_desc');
        if ($sort === 'bonus_asc') {
            $query->orderByRaw('COALESCE(ubb.available_balance, 0) asc')->orderByDesc('users.id');
        } elseif ($sort === 'bonus_desc') {
            $query->orderByRaw('COALESCE(ubb.available_balance, 0) desc')->orderByDesc('users.id');
        } else {
            $query->orderByDesc('users.id');
        }

        $users = $query->paginate($perPage);

        $users->getCollection()->transform(function (User $user) {
            return [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'contact_email' => $user->contact_email,
                'telegram_username' => $user->telegram_username,
                'brand_name' => $user->brand_name,
                'roles' => $user->roles->pluck('role')->values(),
                'primary_role' => $user->primary_role,
                'verified' => (bool) $user->email_verified_at,
                'developer_banned_at' => $user->developer_banned_at,
                'developer_verified_by_admin' => (bool) $user->developer_verified_by_admin,
                'banned_at' => $user->banned_at,
                'ban_reason' => $user->ban_reason,
                'bonus_balance' => (int) ($user->bonus_balance ?? 0),
                'is_vip' => $user->isVip(),
                'vip_expires_at' => $user->vip_expires_at?->toIso8601String(),
                'created_at' => $user->created_at,
            ];
        });

        return response()->json([
            'data' => $users->items(),
            'meta' => [
                'current_page' => $users->currentPage(),
                'per_page' => $users->perPage(),
                'total' => $users->total(),
                'last_page' => $users->lastPage(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', Rule::in(['blogger'])],
            'verify_email' => ['sometimes', 'boolean'],
        ]);

        $email = strtolower(trim($data['email']));
        $verifyEmail = (bool) ($data['verify_email'] ?? true);

        $user = User::create([
            'name' => $data['name'],
            'email' => $email,
            'password' => Hash::make($data['password']),
            'email_verified_at' => $verifyEmail ? now() : null,
        ]);

        UserRole::create(['user_id' => $user->id, 'role' => 'user']);
        UserRole::create(['user_id' => $user->id, 'role' => $data['role']]);

        $user->load('roles');

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'roles' => $user->roles->pluck('role')->values(),
                'primary_role' => $user->primary_role,
                'verified' => (bool) $user->email_verified_at,
                'created_at' => $user->created_at,
            ],
        ], 201);
    }

    public function ban(Request $request, int $id)
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $user = User::findOrFail($id);
        $user->forceFill([
            'banned_at' => now(),
            'ban_reason' => $data['reason'] ?? null,
        ])->save();

        $this->notificationService->notifyUserModeration(
            $user,
            'banned',
            $data['reason'] ?? null
        );

        return response()->json(['success' => true]);
    }

    public function unban(int $id)
    {
        $user = User::findOrFail($id);
        $user->forceFill([
            'banned_at' => null,
            'ban_reason' => null,
        ])->save();

        $this->notificationService->notifyUserModeration($user, 'unbanned');

        return response()->json(['success' => true]);
    }

    public function destroy(int $id)
    {
        $user = User::findOrFail($id);
        $user->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Включить/выключить VIP у текущего администратора (для тестов в приложении).
     * Body: { "enabled": true|false }
     */
    public function setMyVip(Request $request)
    {
        return $this->applyVip($request, (int) $request->user()->id);
    }

    /**
     * Включить/выключить VIP у пользователя.
     * Body: { "enabled": true|false }
     */
    public function setVip(Request $request, int $id)
    {
        return $this->applyVip($request, $id);
    }

    private function applyVip(Request $request, int $userId)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $user = User::findOrFail($userId);
        $enabled = (bool) $data['enabled'];

        if ($enabled) {
            // Бессрочный VIP для тестов: is_vip=true, срок не задан.
            $user->forceFill([
                'is_vip' => true,
                'vip_expires_at' => null,
            ])->save();
        } else {
            $user->forceFill([
                'is_vip' => false,
            ])->save();
        }

        $user->refresh();

        return response()->json([
            'success' => true,
            'is_vip' => $user->isVip(),
            'vip_expires_at' => $user->vip_expires_at?->toIso8601String(),
        ]);
    }
}
