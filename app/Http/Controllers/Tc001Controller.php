<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DeveloperIncomeDisplayService;
use Illuminate\Http\Request;

class Tc001Controller extends Controller
{
    public function linkStatus(Request $request)
    {
        $user = $request->user();

        return response()->json([
            'active' => $this->hasActiveToken($user),
            'created_at' => optional($user->tc001_token_created_at)->toIso8601String(),
            'revoked_at' => optional($user->tc001_token_revoked_at)->toIso8601String(),
        ]);
    }

    public function createLink(Request $request)
    {
        $user = $request->user();

        $token = bin2hex(random_bytes(20));
        $user->tc001_token_hash = $this->hashToken($token);
        $user->tc001_token_created_at = now();
        $user->tc001_token_revoked_at = null;
        $user->save();

        $link = $this->buildLink($request, $token);

        return response()->json([
            'active' => true,
            'link' => $link,
            'token' => $token,
            'created_at' => $user->tc001_token_created_at->toIso8601String(),
        ]);
    }

    public function revokeLink(Request $request)
    {
        $user = $request->user();

        $user->tc001_token_hash = null;
        $user->tc001_token_revoked_at = now();
        $user->save();

        return response()->json([
            'active' => false,
            'revoked_at' => $user->tc001_token_revoked_at->toIso8601String(),
        ]);
    }

    public function show(Request $request, string $token)
    {
        $user = $this->findUserByToken($token);
        if (! $user || ! in_array('developer', $user->getRoleNames(), true)) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $service = app(DeveloperIncomeDisplayService::class);
        $payload = $service->buildForDeveloper($user->id);
        $display = $payload['display'];

        $user->tc001_last_used_at = now();
        $user->tc001_last_used_ip = $request->ip();
        $user->tc001_last_used_user_agent = substr((string) $request->userAgent(), 0, 512);
        $user->save();

        if ($this->wantsText($request)) {
            $text = $request->query('compact') === '1'
                ? $display['compact']
                : $display['text'];

            return response($text, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        return response()->json([
            'developer_id' => $user->id,
            'period' => $payload['period'],
            'revenue' => $payload['revenue'],
            'change' => $display['change'],
            'display' => $display,
        ]);
    }

    private function wantsText(Request $request): bool
    {
        if ($request->query('format') === 'text') {
            return true;
        }

        return str_contains((string) $request->header('Accept'), 'text/plain');
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private function findUserByToken(string $token): ?User
    {
        return User::where('tc001_token_hash', $this->hashToken($token))
            ->whereNull('tc001_token_revoked_at')
            ->first();
    }

    private function buildLink(Request $request, string $token): string
    {
        $base = rtrim(config('app.url', $request->getSchemeAndHttpHost()), '/');

        return $base.'/api/tc001/'.$token;
    }

    private function hasActiveToken(User $user): bool
    {
        return ! empty($user->tc001_token_hash) && $user->tc001_token_revoked_at === null;
    }
}
