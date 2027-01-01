<?php

namespace App\Http\Controllers;

use App\Mail\DeveloperOfferUpdatedNotification;
use App\Models\DeveloperOfferAcceptance;
use App\Models\DeveloperOfferDocument;
use App\Models\Upload;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class DeveloperOfferController extends Controller
{
    public function status(Request $request)
    {
        $user = $request->user();
        if (! in_array('developer', $user->getRoleNames(), true)) {
            return response()->json(['message' => 'Доступ запрещен'], 403);
        }

        $document = DeveloperOfferDocument::query()
            ->with('upload')
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();

        if (! $document) {
            return response()->json([
                'success' => true,
                'requires_acceptance' => false,
                'document' => null,
                'acceptance' => null,
            ]);
        }

        $acceptance = DeveloperOfferAcceptance::query()
            ->where('user_id', $user->id)
            ->where('developer_offer_document_id', $document->id)
            ->first();

        return response()->json([
            'success' => true,
            'requires_acceptance' => $acceptance === null,
            'document' => [
                'id' => $document->id,
                'version' => $document->version,
                'published_at' => optional($document->published_at)->toIso8601String(),
                'url' => $document->upload ? $this->buildPublicUploadUrl($document->upload->filename) : null,
                'filename' => $document->upload->original_name ?? $document->upload?->filename,
            ],
            'acceptance' => $acceptance ? [
                'accepted_at' => optional($acceptance->accepted_at)->toIso8601String(),
            ] : null,
        ]);
    }

    public function accept(Request $request)
    {
        $user = $request->user();
        if (! in_array('developer', $user->getRoleNames(), true)) {
            return response()->json(['message' => 'Доступ запрещен'], 403);
        }

        $request->validate([
            'accepted' => ['required', 'boolean', 'accepted'],
        ], [
            'accepted.accepted' => 'Для продолжения нужно принять условия оферты.',
        ]);

        $document = DeveloperOfferDocument::query()
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();

        if (! $document) {
            return response()->json([
                'message' => 'Актуальная версия оферты не найдена.',
            ], 422);
        }

        $acceptance = DeveloperOfferAcceptance::query()->firstOrCreate(
            [
                'user_id' => $user->id,
                'developer_offer_document_id' => $document->id,
            ],
            [
                'accepted_at' => now(),
                'accepted_ip' => (string) $request->ip(),
                'accepted_user_agent' => (string) $request->userAgent(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Условия оферты приняты.',
            'accepted_at' => optional($acceptance->accepted_at)->toIso8601String(),
            'document_version' => $document->version,
        ]);
    }

    public function adminShow()
    {
        $current = DeveloperOfferDocument::query()
            ->with(['upload', 'uploadedByAdmin'])
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();

        $history = DeveloperOfferDocument::query()
            ->with(['upload', 'uploadedByAdmin'])
            ->orderByDesc('version')
            ->limit(15)
            ->get()
            ->map(fn (DeveloperOfferDocument $doc) => [
                'id' => $doc->id,
                'version' => $doc->version,
                'is_active' => (bool) $doc->is_active,
                'published_at' => optional($doc->published_at)->toIso8601String(),
                'filename' => $doc->upload->original_name ?? $doc->upload?->filename,
                'url' => $doc->upload ? $this->buildPublicUploadUrl($doc->upload->filename) : null,
                'uploaded_by_admin' => $doc->uploadedByAdmin ? [
                    'id' => $doc->uploadedByAdmin->id,
                    'name' => $doc->uploadedByAdmin->name,
                    'email' => $doc->uploadedByAdmin->email,
                ] : null,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'current' => $current ? [
                'id' => $current->id,
                'version' => $current->version,
                'published_at' => optional($current->published_at)->toIso8601String(),
                'filename' => $current->upload->original_name ?? $current->upload?->filename,
                'url' => $current->upload ? $this->buildPublicUploadUrl($current->upload->filename) : null,
            ] : null,
            'history' => $history,
        ]);
    }

    public function adminUpload(Request $request)
    {
        $data = $request->validate([
            'upload_id' => ['required', 'integer', 'exists:uploads,id'],
        ]);

        $upload = Upload::query()->findOrFail((int) $data['upload_id']);
        $isPdfMime = in_array((string) $upload->mime, ['application/pdf', 'application/x-pdf'], true);
        $isPdfName = str_ends_with(strtolower((string) $upload->original_name), '.pdf')
            || str_ends_with(strtolower((string) $upload->filename), '.pdf');

        if (! $isPdfMime && ! $isPdfName) {
            return response()->json([
                'message' => 'Нужно загрузить файл договора в формате PDF.',
            ], 422);
        }

        $newVersion = DB::transaction(function () use ($upload, $request) {
            DeveloperOfferDocument::query()->where('is_active', true)->update(['is_active' => false]);
            $maxVersion = (int) (DeveloperOfferDocument::query()->max('version') ?? 0);
            $nextVersion = $maxVersion + 1;

            DeveloperOfferDocument::query()->create([
                'upload_id' => $upload->id,
                'version' => $nextVersion,
                'is_active' => true,
                'uploaded_by_admin_id' => $request->user()?->id,
                'published_at' => now(),
            ]);

            return $nextVersion;
        });

        $notificationStats = $this->notifyDevelopersAboutOfferUpdate($newVersion);

        return response()->json([
            'success' => true,
            'message' => 'Новая версия оферты опубликована. Согласия разработчиков с прошлой версией аннулированы.',
            'version' => $newVersion,
            'email_notifications' => $notificationStats,
        ]);
    }

    public function adminApprovedDevelopers(Request $request)
    {
        $perPage = min(max((int) $request->query('per_page', 20), 1), 100);
        $search = trim((string) $request->query('q', ''));

        $activeOffer = DeveloperOfferDocument::query()
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();

        $query = User::query()
            ->whereHas('roles', fn ($q) => $q->where('role', 'developer'))
            ->where('developer_verified_by_admin', true)
            ->whereNull('developer_banned_at')
            ->where('payment_approved_by_admin', true);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('brand_name', 'like', '%'.$search.'%');
            });
        }

        $developers = $query
            ->select([
                'id',
                'name',
                'email',
                'brand_name',
                'payment_approved_by_admin',
                'developer_verified_by_admin',
                'developer_banned_at',
                'created_at',
            ])
            ->orderBy('brand_name')
            ->orderBy('name')
            ->paginate($perPage);

        $acceptedMap = [];
        if ($activeOffer && $developers->getCollection()->isNotEmpty()) {
            $rows = DeveloperOfferAcceptance::query()
                ->where('developer_offer_document_id', $activeOffer->id)
                ->whereIn('user_id', $developers->getCollection()->pluck('id'))
                ->get(['user_id', 'accepted_at']);
            foreach ($rows as $row) {
                $acceptedMap[(int) $row->user_id] = optional($row->accepted_at)->toIso8601String();
            }
        }

        return response()->json([
            'success' => true,
            'active_offer_version' => $activeOffer?->version,
            'items' => $developers->getCollection()->map(function (User $dev) use ($acceptedMap) {
                $acceptedAt = $acceptedMap[(int) $dev->id] ?? null;

                return [
                    'id' => $dev->id,
                    'name' => $dev->name,
                    'email' => $dev->email,
                    'brand_name' => $dev->brand_name,
                    'offer_accepted_current' => $acceptedAt !== null,
                    'offer_accepted_at' => $acceptedAt,
                ];
            })->values(),
            'meta' => [
                'current_page' => $developers->currentPage(),
                'per_page' => $developers->perPage(),
                'total' => $developers->total(),
                'last_page' => $developers->lastPage(),
            ],
        ]);
    }

    public function adminRemindUnacceptedDevelopers(Request $request)
    {
        $activeOffer = DeveloperOfferDocument::query()
            ->where('is_active', true)
            ->orderByDesc('version')
            ->first();

        if (! $activeOffer) {
            return response()->json([
                'success' => false,
                'message' => 'Активная версия оферты не найдена.',
            ], 422);
        }

        $pendingDevelopers = $this->resolvePendingDevelopersForOffer((int) $activeOffer->id);
        $stats = $this->sendOfferUpdateNotifications($pendingDevelopers, (int) $activeOffer->version, 'manual_reminder');

        return response()->json([
            'success' => true,
            'message' => 'Рассылка по разработчикам, не принявшим оферту, завершена.',
            'offer_version' => (int) $activeOffer->version,
            'email_notifications' => $stats,
        ]);
    }

    private function buildPublicUploadUrl(string $filename): string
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
        if (str_contains($host, 'dev.watchapps.ru')) {
            return 'https://dev.watchapps.ru/storage/uploads/'.$filename;
        }
        if (str_contains($host, 'watchapps.ru')) {
            return 'https://watchapps.ru/storage/uploads/'.$filename;
        }

        $protocol = 'https';
        if ($request->header('X-Forwarded-Proto') === 'http') {
            $protocol = 'http';
        }
        $port = $request->getPort();

        return $protocol.'://'.$host.($port && $port !== 80 && $port !== 443 ? ':'.$port : '').'/storage/uploads/'.$filename;
    }

    private function notifyDevelopersAboutOfferUpdate(int $offerVersion): array
    {
        $developers = User::query()
            ->whereHas('roles', fn ($q) => $q->where('role', 'developer'))
            ->where('developer_verified_by_admin', true)
            ->whereNull('developer_banned_at')
            ->where('payment_approved_by_admin', true)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->get(['id', 'name', 'email', 'brand_name']);

        return $this->sendOfferUpdateNotifications($developers, $offerVersion, 'new_offer_publish');
    }

    private function sendOfferUpdateNotifications($developers, int $offerVersion, string $reason): array
    {
        $sent = 0;
        $failed = 0;

        foreach ($developers as $developer) {
            try {
                Mail::to($developer->email)->send(new DeveloperOfferUpdatedNotification($developer, $offerVersion));
                $sent++;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Failed to send developer offer update notification', [
                    'developer_id' => (int) $developer->id,
                    'developer_email' => $developer->email,
                    'offer_version' => $offerVersion,
                    'reason' => $reason,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('Developer offer update notifications processed', [
            'offer_version' => $offerVersion,
            'reason' => $reason,
            'total_recipients' => $developers->count(),
            'sent' => $sent,
            'failed' => $failed,
        ]);

        return [
            'total_recipients' => $developers->count(),
            'sent' => $sent,
            'failed' => $failed,
        ];
    }

    private function resolvePendingDevelopersForOffer(int $offerDocumentId)
    {
        $acceptedUserIds = DeveloperOfferAcceptance::query()
            ->where('developer_offer_document_id', $offerDocumentId)
            ->pluck('user_id');

        $query = User::query()
            ->whereHas('roles', fn ($q) => $q->where('role', 'developer'))
            ->where('developer_verified_by_admin', true)
            ->whereNull('developer_banned_at')
            ->where('payment_approved_by_admin', true)
            ->whereNotNull('email')
            ->where('email', '!=', '');

        if ($acceptedUserIds->isNotEmpty()) {
            $query->whereNotIn('id', $acceptedUserIds);
        }

        return $query->get(['id', 'name', 'email', 'brand_name']);
    }
}
