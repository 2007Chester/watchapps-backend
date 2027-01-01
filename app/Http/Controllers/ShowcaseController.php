<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessShowcaseMediaJob;
use App\Models\AppSetting;
use App\Models\Showcase;
use App\Models\ShowcaseComment;
use App\Models\ShowcaseLike;
use App\Models\Upload;
use App\Models\Watchface;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfaceSale;
use App\Services\NotificationService;
use App\Support\ShowcaseAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ShowcaseController extends Controller
{
    private const ALLOWED_IMAGE_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    private const ALLOWED_VIDEO_MIMES = [
        'video/mp4',
        'video/webm',
        'video/quicktime',
    ];

    private const MAX_VIDEO_BYTES = 20 * 1024 * 1024;

    private const MAX_VIDEO_DURATION_SECONDS = 6.0;

    /**
     * Публичная лента одобренных обзоров.
     * GET /api/showcases
     *
     * sort=popular (стр. 1): 70% popular-score + 30% latest без дублей.
     * sort=popular (стр. 2+): popular-score без id первой страницы.
     */
    public function index(Request $request)
    {
        $sort = $request->query('sort', 'latest');
        $watchfaceId = $request->query('watchface_id');
        $watchfaceId = $watchfaceId !== null && $watchfaceId !== '' ? (int) $watchfaceId : null;
        $perPage = min(50, max(1, (int) $request->query('per_page', 24)));
        $page = max(1, (int) $request->query('page', 1));

        $baseWith = [
            'user:id,name',
            'watchface:id,title,slug,developer_id',
            'watchface.developer:id,brand_name,name',
            'watchface.files' => fn ($q) => $q->where('type', 'icon')->with('upload')->limit(1),
            'upload',
        ];

        $baseQuery = Showcase::query()->approved()->with($baseWith);
        if ($watchfaceId) {
            $baseQuery->where('watchface_id', $watchfaceId);
        }

        $total = (clone $baseQuery)->count();
        // Первая страница popular — mix и может быть короче per_page, если обзоров меньше.
        $firstPageSize = min($perPage, $total);
        $lastPage = $sort === 'popular'
            ? max(1, 1 + (int) ceil(max(0, $total - $firstPageSize) / $perPage))
            : max(1, (int) ceil($total / $perPage));

        if ($sort === 'popular' && $page === 1) {
            $items = $this->mixPopularWithLatest($perPage, $watchfaceId, $baseWith);
        } elseif ($sort === 'popular') {
            // Mix первой страницы забирает часть хитов и свежие. Продолжение — popular-score
            // без этих id, иначе один обзор попадает в сетку дважды и LazyGrid падает.
            $shownOnFirstPage = $this->mixPopularWithLatest($perPage, $watchfaceId, $baseWith)
                ->pluck('id')
                ->all();
            $query = clone $baseQuery;
            if ($shownOnFirstPage !== []) {
                $query->whereNotIn('id', $shownOnFirstPage);
            }
            $this->applyPopularOrdering($query);
            $items = $query->skip(max(0, ($page - 2) * $perPage))->take($perPage)->get();
        } else {
            $items = (clone $baseQuery)
                ->orderByDesc('id')
                ->skip(($page - 1) * $perPage)
                ->take($perPage)
                ->get();
        }

        $user = $request->user() ?? Auth::guard('sanctum')->user();
        $likedIds = $this->likedIdsForUser($user, $items->pluck('id')->all());
        $data = $items->map(fn (Showcase $s) => $this->serializeShowcase($s, $request, $likedIds));

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
        ]);
    }

    /**
     * Секция обзоров для главной (под скидками).
     * Тот же mix, что у «Популярные» на 1-й странице: 70% popular-score + 30% latest без дублей.
     * GET /api/showcases/homepage
     */
    public function homepage(Request $request)
    {
        $raw = AppSetting::getValue('homepage_showcases_enabled', 'true');
        $enabled = ! in_array(strtolower((string) $raw), ['0', 'false', 'off', 'no'], true);
        if (! $enabled) {
            return response()->json([
                'enabled' => false,
                'data' => [],
            ]);
        }

        $limit = min(20, max(1, (int) $request->query('limit', 10)));
        // Гостевой ответ кэшируем; для авторизованных (лайки) — без кэша.
        $user = $request->user() ?? Auth::guard('sanctum')->user();
        $build = function () use ($request, $limit, $user) {
            $baseWith = [
                'user:id,name',
                'watchface:id,title,slug,developer_id',
                'watchface.developer:id,brand_name,name',
                'watchface.files' => fn ($q) => $q->where('type', 'icon')->with('upload')->limit(1),
                'upload',
            ];
            $items = $this->mixPopularWithLatest($limit, null, $baseWith);
            $likedIds = $this->likedIdsForUser($user, $items->pluck('id')->all());
            $data = $items->map(fn (Showcase $s) => $this->serializeShowcase($s, $request, $likedIds));

            return [
                'enabled' => true,
                'data' => $data,
            ];
        };

        if ($user) {
            return response()->json($build());
        }

        $payload = Cache::remember(
            'showcases:homepage:guest:'.$limit,
            120,
            $build
        );

        return response()->json($payload);
    }

    /**
     * Обзоры текущего пользователя (все статусы).
     * GET /api/my/showcases
     */
    public function mine(Request $request)
    {
        $user = $request->user();
        $perPage = min(50, max(1, (int) $request->query('per_page', 24)));

        $paginator = Showcase::query()
            ->where('user_id', $user->id)
            ->with([
                'watchface:id,title,slug,developer_id',
                'watchface.developer:id,brand_name,name',
                'watchface.files' => fn ($q) => $q->where('type', 'icon')->with('upload')->limit(1),
                'upload',
            ])
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = $paginator->getCollection()->map(fn (Showcase $s) => $this->serializeShowcase($s, $request, []));

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Купленные и собственные (разработчик) циферблаты для формы создания.
     * GET /api/showcases/eligible-watchfaces
     */
    public function eligibleWatchfaces(Request $request)
    {
        $user = $request->user();

        $purchasedIds = WatchfaceSale::active()
            ->where('user_id', $user->id)
            ->pluck('watchface_id');

        $ownIds = Watchface::query()
            ->where('developer_id', $user->id)
            ->pluck('id');

        $watchfaceIds = $purchasedIds->merge($ownIds)->unique()->values();

        $preferredWatchfaceId = null;
        if ($watchfaceIds->isNotEmpty()) {
            $preferredWatchfaceId = WatchfaceInstallation::query()
                ->where('user_id', $user->id)
                ->where('status', 'installed')
                ->whereNotNull('watchface_id')
                ->whereIn('watchface_id', $watchfaceIds)
                ->orderByDesc('id')
                ->value('watchface_id');

            if ($preferredWatchfaceId === null) {
                $preferredWatchfaceId = WatchfaceSale::active()
                    ->where('user_id', $user->id)
                    ->whereIn('watchface_id', $watchfaceIds)
                    ->orderByDesc('id')
                    ->value('watchface_id');
            }
        }

        $watchfaces = Watchface::query()
            ->whereIn('id', $watchfaceIds)
            ->where('status', 'published')
            ->whereNull('banned_at')
            ->with(['files' => fn ($q) => $q->where('type', 'icon')->with('upload')->limit(1)])
            ->orderBy('title')
            ->get(['id', 'title', 'slug']);

        if ($preferredWatchfaceId !== null) {
            $watchfaces = $watchfaces
                ->sortBy(fn (Watchface $wf) => (int) $wf->id === (int) $preferredWatchfaceId ? 0 : 1)
                ->values();
        }

        $data = $watchfaces->map(function (Watchface $wf) use ($request) {
            $iconFile = $wf->files->first();
            $iconUrl = null;
            if ($iconFile && $iconFile->upload) {
                $filename = $iconFile->upload->optimized_filename
                    ?: $iconFile->upload->thumbnail_filename
                    ?: $iconFile->upload->filename;
                if ($filename) {
                    $iconUrl = $this->uploadUrl($filename, $request);
                }
            }

            return [
                'id' => $wf->id,
                'title' => $wf->title,
                'slug' => $wf->slug,
                'icon' => $iconUrl,
            ];
        });

        return response()->json([
            'data' => $data,
            'preferred_watchface_id' => $preferredWatchfaceId ? (int) $preferredWatchfaceId : null,
        ]);
    }

    /**
     * Карточка обзора.
     * GET /api/showcases/{id}
     */
    public function show(Request $request, $id)
    {
        $showcase = Showcase::with([
            'user:id,name',
            'watchface:id,title,slug,developer_id',
            'watchface.developer:id,brand_name,name',
            'watchface.files' => fn ($q) => $q->where('type', 'icon')->with('upload')->limit(1),
            'upload',
        ])->findOrFail($id);

        $user = $request->user() ?? Auth::guard('sanctum')->user();
        $isAuthor = $user && (int) $user->id === (int) $showcase->user_id;
        $isAdmin = $user && $user->hasAnyRole(['admin']);

        if (! $showcase->isApproved() && ! $isAuthor && ! $isAdmin) {
            return response()->json(['message' => 'Обзор не найден'], 404);
        }

        $likedIds = $this->likedIdsForUser($user, [$showcase->id]);
        $this->recordView($showcase, $request);
        $showcase->refresh();

        return response()->json($this->serializeShowcase($showcase, $request, $likedIds, true));
    }

    /**
     * JPEG для Open Graph / Telegram link preview (WebP Telegram не показывает).
     * GET /api/showcases/{id}/og-image
     */
    public function ogImage(Request $request, $id)
    {
        $showcase = Showcase::with('upload')->findOrFail($id);
        $user = $request->user() ?? Auth::guard('sanctum')->user();
        $isAuthor = $user && (int) $user->id === (int) $showcase->user_id;
        $isAdmin = $user && $user->hasAnyRole(['admin']);

        if (! $showcase->isApproved() && ! $isAuthor && ! $isAdmin) {
            abort(404);
        }

        $path = $showcase->ogImageLocalPath();
        if (! $path) {
            abort(404);
        }

        $mime = match (strtolower((string) pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return response()->file($path, [
            'Content-Type' => $mime,
            'Cache-Control' => 'public, max-age=86400, stale-while-revalidate=604800',
        ]);
    }

    /**
     * Засчитать просмотр обзора.
     * POST /api/showcases/{id}/view
     */
    public function view(Request $request, $id)
    {
        $showcase = Showcase::query()->findOrFail($id);
        $user = $request->user() ?? Auth::guard('sanctum')->user();
        $isAuthor = $user && (int) $user->id === (int) $showcase->user_id;
        $isAdmin = $user && $user->hasAnyRole(['admin']);

        if (! $showcase->isApproved() && ! $isAuthor && ! $isAdmin) {
            return response()->json(['message' => 'Обзор не найден'], 404);
        }

        $counted = $this->recordView($showcase, $request);
        $showcase->refresh();

        return response()->json([
            'ok' => true,
            'counted' => $counted,
            'views_count' => (int) $showcase->views_count,
        ]);
    }

    /**
     * Создать обзор (на модерацию).
     * POST /api/showcases
     */
    public function store(Request $request)
    {
        $user = $request->user();

        $data = $request->validate([
            'watchface_id' => 'required|integer|exists:watchfaces,id',
            'upload_id' => 'required|integer|exists:uploads,id',
            'caption' => 'nullable|string|max:500',
            'trim_start' => 'nullable|numeric|min:0',
            'trim_end' => 'nullable|numeric|gt:trim_start',
        ]);

        if (! ShowcaseAccess::canPublish($user, (int) $data['watchface_id'])) {
            return response()->json([
                'message' => 'Публиковать обзор можно только для купленного или установленного циферблата',
            ], 403);
        }

        $watchface = Watchface::query()
            ->where('id', $data['watchface_id'])
            ->where('status', 'published')
            ->whereNull('banned_at')
            ->first();

        if (! $watchface) {
            return response()->json(['message' => 'Циферблат недоступен'], 422);
        }

        $upload = Upload::findOrFail($data['upload_id']);
        if ((int) $upload->user_id !== (int) $user->id) {
            return response()->json(['message' => 'Файл не принадлежит вам'], 403);
        }

        $trimStart = array_key_exists('trim_start', $data) ? (float) $data['trim_start'] : null;
        $trimEnd = array_key_exists('trim_end', $data) ? (float) $data['trim_end'] : null;
        if (($trimStart === null) xor ($trimEnd === null)) {
            return response()->json(['message' => 'Укажите и начало, и конец отрезка'], 422);
        }
        if ($trimStart !== null && $trimEnd !== null) {
            if ($trimEnd - $trimStart > self::MAX_VIDEO_DURATION_SECONDS + 0.15) {
                return response()->json(['message' => 'Отрезок видео не длиннее 6 секунд'], 422);
            }
            if ($trimEnd - $trimStart < 0.4) {
                return response()->json(['message' => 'Отрезок слишком короткий'], 422);
            }
        }

        $mediaError = $this->validateUploadMedia($upload, $trimStart, $trimEnd);
        if ($mediaError !== null) {
            return response()->json(['message' => $mediaError], 422);
        }

        // Тяжёлую optimize/ffmpeg не ждём в HTTP — очередь ProcessShowcaseMediaJob
        $showcase = Showcase::create([
            'user_id' => $user->id,
            'watchface_id' => $watchface->id,
            'upload_id' => $upload->id,
            'caption' => $data['caption'] ?? null,
            'status' => Showcase::STATUS_PENDING,
        ]);

        $showcase->load([
            'user:id,name,email',
            'watchface:id,title,slug,developer_id',
            'watchface.developer:id,brand_name,name',
            'watchface.files' => fn ($q) => $q->where('type', 'icon')->with('upload')->limit(1),
            'upload',
        ]);

        ProcessShowcaseMediaJob::dispatch($showcase->id, $trimStart, $trimEnd)->afterCommit();

        return response()->json([
            'message' => 'Обзор отправлен на модерацию',
            'showcase' => $this->serializeShowcase($showcase, $request, []),
        ], 201);
    }

    /**
     * Удалить обзор.
     * DELETE /api/showcases/{id}
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $showcase = Showcase::findOrFail($id);

        $isAuthor = (int) $user->id === (int) $showcase->user_id;
        $isAdmin = $user->hasAnyRole(['admin']);

        if (! $isAuthor && ! $isAdmin) {
            return response()->json(['message' => 'Недостаточно прав'], 403);
        }

        $showcase->delete();

        return response()->json([
            'success' => true,
            'message' => 'Обзор удалён',
        ]);
    }

    /**
     * POST /api/showcases/{id}/like
     */
    public function like(Request $request, $id)
    {
        $user = $request->user();
        $showcase = Showcase::approved()->findOrFail($id);

        $existing = ShowcaseLike::where('user_id', $user->id)
            ->where('showcase_id', $showcase->id)
            ->first();

        if ($existing) {
            return response()->json([
                'message' => 'Лайк уже поставлен',
                'liked' => true,
                'likes_count' => (int) $showcase->likes_count,
            ]);
        }

        DB::transaction(function () use ($user, $showcase) {
            ShowcaseLike::create([
                'user_id' => $user->id,
                'showcase_id' => $showcase->id,
            ]);
            $showcase->increment('likes_count');
        });

        $showcase->refresh();

        try {
            app(NotificationService::class)->notifyShowcaseLiked($showcase, $user);
        } catch (\Throwable $e) {
            // не блокируем ответ
        }

        return response()->json([
            'message' => 'Лайк поставлен',
            'liked' => true,
            'likes_count' => (int) $showcase->likes_count,
        ], 201);
    }

    /**
     * DELETE /api/showcases/{id}/like
     */
    public function unlike(Request $request, $id)
    {
        $user = $request->user();
        $showcase = Showcase::approved()->findOrFail($id);

        $like = ShowcaseLike::where('user_id', $user->id)
            ->where('showcase_id', $showcase->id)
            ->first();

        if (! $like) {
            return response()->json([
                'message' => 'Лайк не найден',
                'liked' => false,
                'likes_count' => (int) $showcase->likes_count,
            ], 404);
        }

        DB::transaction(function () use ($like, $showcase) {
            $like->delete();
            if ($showcase->likes_count > 0) {
                $showcase->decrement('likes_count');
            }
        });

        $showcase->refresh();

        return response()->json([
            'message' => 'Лайк снят',
            'liked' => false,
            'likes_count' => (int) $showcase->likes_count,
        ]);
    }

    /**
     * POST /api/showcases/{id}/like/toggle
     */
    public function toggleLike(Request $request, $id)
    {
        $user = $request->user();
        $showcase = Showcase::approved()->findOrFail($id);

        $like = ShowcaseLike::where('user_id', $user->id)
            ->where('showcase_id', $showcase->id)
            ->first();

        if ($like) {
            DB::transaction(function () use ($like, $showcase) {
                $like->delete();
                if ($showcase->likes_count > 0) {
                    $showcase->decrement('likes_count');
                }
            });
            $showcase->refresh();

            return response()->json([
                'message' => 'Лайк снят',
                'liked' => false,
                'likes_count' => (int) $showcase->likes_count,
            ]);
        }

        DB::transaction(function () use ($user, $showcase) {
            ShowcaseLike::create([
                'user_id' => $user->id,
                'showcase_id' => $showcase->id,
            ]);
            $showcase->increment('likes_count');
        });
        $showcase->refresh();

        try {
            app(NotificationService::class)->notifyShowcaseLiked($showcase, $user);
        } catch (\Throwable $e) {
            // не блокируем ответ
        }

        return response()->json([
            'message' => 'Лайк поставлен',
            'liked' => true,
            'likes_count' => (int) $showcase->likes_count,
        ], 201);
    }

    /**
     * GET /api/showcases/{id}/comments
     * Корневые комментарии — сверху старые, снизу новые; ответы вложены так же.
     */
    public function comments(Request $request, $id)
    {
        $showcase = Showcase::findOrFail($id);
        $user = $request->user() ?? Auth::guard('sanctum')->user();
        $isAuthor = $user && (int) $user->id === (int) $showcase->user_id;
        $isAdmin = $user && $user->hasAnyRole(['admin']);

        if (! $showcase->isApproved() && ! $isAuthor && ! $isAdmin) {
            return response()->json(['message' => 'Обзор не найден'], 404);
        }

        $perPage = min(50, max(1, (int) $request->query('per_page', 30)));
        $paginator = ShowcaseComment::query()
            ->where('showcase_id', $showcase->id)
            ->whereNull('parent_id')
            ->with([
                'user:id,name',
                'replies' => fn ($q) => $q->with('user:id,name')->orderBy('id'),
            ])
            ->orderBy('id')
            ->paginate($perPage);

        $items = $paginator->getCollection()->map(
            fn (ShowcaseComment $c) => $this->serializeComment($c, withReplies: true)
        );

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * POST /api/showcases/{id}/comments
     */
    public function storeComment(Request $request, $id)
    {
        $user = $request->user();
        $showcase = Showcase::approved()->findOrFail($id);

        $data = $request->validate([
            'body' => 'required|string|min:1|max:1000',
            'parent_id' => 'nullable|integer|exists:showcase_comments,id',
        ]);

        $parentId = null;
        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = ShowcaseComment::query()
                ->where('showcase_id', $showcase->id)
                ->find($data['parent_id']);
            if (! $parent) {
                return response()->json(['message' => 'Родительский комментарий не найден'], 422);
            }
            // Один уровень вложенности: ответ на ответ → к корневому
            $parentId = $parent->parent_id ? (int) $parent->parent_id : (int) $parent->id;
            if ($parent->parent_id) {
                $parent = ShowcaseComment::query()
                    ->where('showcase_id', $showcase->id)
                    ->whereNull('parent_id')
                    ->find($parentId);
                if (! $parent) {
                    return response()->json(['message' => 'Родительский комментарий не найден'], 422);
                }
            }
        }

        $comment = ShowcaseComment::create([
            'showcase_id' => $showcase->id,
            'user_id' => $user->id,
            'parent_id' => $parentId,
            'body' => trim($data['body']),
        ]);
        $showcase->increment('comments_count');
        $comment->load('user:id,name');

        try {
            $notifications = app(NotificationService::class);
            if ($parentId && $parent) {
                $notifications->notifyShowcaseCommentReply(
                    $showcase,
                    $user,
                    $parent,
                    $comment
                );
                // Автору обзора — как о новом комментарии, если это не он и не автор родителя
                // (автору родителя уже ушёл reply-push)
                if ((int) $showcase->user_id !== (int) $parent->user_id) {
                    $notifications->notifyShowcaseCommented($showcase, $user, $comment->body);
                }
            } else {
                $notifications->notifyShowcaseCommented($showcase, $user, $comment->body);
            }
        } catch (\Throwable $e) {
            // не блокируем ответ
        }

        return response()->json([
            'message' => $parentId ? 'Ответ добавлен' : 'Комментарий добавлен',
            'comment' => $this->serializeComment($comment),
            'comments_count' => (int) $showcase->fresh()->comments_count,
        ], 201);
    }

    /**
     * PUT/PATCH /api/showcases/{id}/comments/{commentId}
     */
    public function updateComment(Request $request, $id, $commentId)
    {
        $user = $request->user();
        $showcase = Showcase::approved()->findOrFail($id);
        $comment = ShowcaseComment::where('showcase_id', $showcase->id)->findOrFail($commentId);

        if ((int) $user->id !== (int) $comment->user_id) {
            return response()->json(['message' => 'Недостаточно прав'], 403);
        }

        $data = $request->validate([
            'body' => 'required|string|min:1|max:1000',
        ]);

        $comment->body = trim($data['body']);
        $comment->save();
        $comment->load('user:id,name');

        return response()->json([
            'message' => 'Комментарий обновлён',
            'comment' => $this->serializeComment($comment),
        ]);
    }

    /**
     * DELETE /api/showcases/{id}/comments/{commentId}
     */
    public function destroyComment(Request $request, $id, $commentId)
    {
        $user = $request->user();
        $showcase = Showcase::findOrFail($id);
        $comment = ShowcaseComment::where('showcase_id', $showcase->id)->findOrFail($commentId);

        $canDelete = (int) $user->id === (int) $comment->user_id
            || (int) $user->id === (int) $showcase->user_id
            || $user->hasAnyRole(['admin']);

        if (! $canDelete) {
            return response()->json(['message' => 'Недостаточно прав'], 403);
        }

        $deletedCount = 1;
        if ($comment->parent_id === null) {
            $replyIds = ShowcaseComment::query()
                ->where('parent_id', $comment->id)
                ->pluck('id');
            $deletedCount += $replyIds->count();
            if ($replyIds->isNotEmpty()) {
                ShowcaseComment::query()->whereIn('id', $replyIds)->delete();
            }
        }

        $comment->delete();
        if ($showcase->comments_count > 0) {
            $showcase->decrement('comments_count', min((int) $showcase->comments_count, $deletedCount));
        }

        return response()->json([
            'message' => 'Комментарий удалён',
            'comments_count' => (int) $showcase->fresh()->comments_count,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeComment(ShowcaseComment $comment, bool $withReplies = false): array
    {
        $data = [
            'id' => $comment->id,
            'body' => $comment->body,
            'parent_id' => $comment->parent_id ? (int) $comment->parent_id : null,
            'created_at' => optional($comment->created_at)?->toIso8601String(),
            'user' => [
                'id' => $comment->user?->id,
                'name' => $comment->user?->name,
            ],
        ];

        if ($withReplies) {
            $replies = $comment->relationLoaded('replies')
                ? $comment->replies
                : $comment->replies()->with('user:id,name')->orderBy('id')->get();
            $data['replies'] = $replies
                ->map(fn (ShowcaseComment $reply) => $this->serializeComment($reply))
                ->values()
                ->all();
            $data['replies_count'] = count($data['replies']);
        }

        return $data;
    }

    private function validateUploadMedia(Upload $upload, ?float $trimStart = null, ?float $trimEnd = null): ?string
    {
        $mime = (string) $upload->mime;
        $isImage = in_array($mime, self::ALLOWED_IMAGE_MIMES, true);
        $isVideo = in_array($mime, self::ALLOWED_VIDEO_MIMES, true);

        if (! $isImage && ! $isVideo) {
            return 'Допустимы фото (JPEG, PNG, WebP) или видео (MP4, WebM, MOV)';
        }

        if ($isVideo && (int) $upload->size > self::MAX_VIDEO_BYTES) {
            return 'Видео не должно превышать 20 МБ';
        }

        $path = Storage::disk('public')->path('uploads/'.$upload->filename);
        if (! is_file($path)) {
            return 'Файл загрузки не найден';
        }

        if ($isVideo) {
            $duration = $this->probeVideoDuration($path);
            if ($trimStart !== null && $trimEnd !== null) {
                if ($duration !== null && $trimStart >= $duration) {
                    return 'Начало отрезка за пределами видео';
                }
                // Длину отрезка уже проверили в store; исходник может быть длиннее 5 с
            } elseif ($duration !== null && $duration > self::MAX_VIDEO_DURATION_SECONDS + 0.15) {
                return 'Видео должно быть не длиннее 6 секунд';
            }
        }

        return null;
    }

    private function probeVideoDuration(string $path): ?float
    {
        $ffprobe = trim((string) shell_exec('command -v ffprobe 2>/dev/null'));
        if ($ffprobe === '') {
            return null;
        }

        $cmd = sprintf(
            '%s -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 %s 2>/dev/null',
            escapeshellarg($ffprobe),
            escapeshellarg($path)
        );
        $out = trim((string) shell_exec($cmd));

        return is_numeric($out) ? (float) $out : null;
    }

    private function cachedVideoDurationSeconds(Showcase $showcase): ?int
    {
        $path = $showcase->localMediaPath();
        if (! $path) {
            return null;
        }

        $mtime = @filemtime($path) ?: 0;
        $key = 'showcase_vid_dur_'.(int) $showcase->upload_id.'_'.$mtime;

        $seconds = Cache::remember($key, 60 * 60 * 24 * 30, function () use ($path) {
            $duration = $this->probeVideoDuration($path);
            if ($duration === null || $duration <= 0) {
                return null;
            }

            return max(1, (int) round($duration));
        });

        return is_int($seconds) ? $seconds : null;
    }

    /**
     * @param  list<int>  $likedIds
     */
    private function serializeShowcase(Showcase $showcase, Request $request, array $likedIds, bool $detailed = false): array
    {
        $upload = $showcase->upload;
        $filename = $upload
            ? ($upload->optimized_filename ?: $upload->filename)
            : null;
        $thumb = $upload?->thumbnail_filename;

        $payload = [
            'id' => $showcase->id,
            'caption' => $showcase->caption,
            'status' => $showcase->status,
            'rejection_reason' => $showcase->rejection_reason,
            'likes_count' => (int) $showcase->likes_count,
            'comments_count' => (int) $showcase->comments_count,
            'views_count' => (int) $showcase->views_count,
            'liked' => in_array((int) $showcase->id, $likedIds, true),
            'media_type' => $showcase->isVideo() ? 'video' : 'image',
            'media_url' => $filename ? $this->uploadUrl($filename, $request) : null,
            'thumbnail_url' => $thumb
                ? $this->uploadUrl($thumb, $request)
                : ($filename && ! $showcase->isVideo() ? $this->uploadUrl($filename, $request) : null),
            // Прямой JPEG в /storage (не /api) — в robots.txt Disallow: /api/, TelegramBot картинку оттуда не берёт
            'og_image_url' => $showcase->ogImageUrl()
                ?: $this->publicBaseUrl($request).'/api/showcases/'.$showcase->id.'/og-image',
            'media_duration' => $showcase->isVideo()
                ? $this->cachedVideoDurationSeconds($showcase)
                : null,
            'created_at' => optional($showcase->created_at)?->toIso8601String(),
            'user' => [
                'id' => $showcase->user?->id,
                'name' => $showcase->user?->name,
            ],
            'watchface' => [
                'id' => $showcase->watchface?->id,
                'title' => $showcase->watchface?->title,
                'slug' => $showcase->watchface?->slug,
                'icon' => $this->watchfaceIconUrl($showcase->watchface, $request),
                'brand' => $showcase->watchface?->developer?->brand_name
                    ?: $showcase->watchface?->developer?->name,
            ],
        ];

        if ($detailed) {
            $payload['moderated_at'] = optional($showcase->moderated_at)?->toIso8601String();
        }

        return $payload;
    }

    /**
     * «Популярные»: затухающие лайки + бонус новизны + слабая история.
     *
     * score = Σ exp(-часов_с_лайка / 36)
     *       + 2 / (часов_с_публикации + 12)^0.8
     *       + 0.15 * ln(1 + likes_count)
     *
     * Полураспад лайка ~36 ч (плавное затухание без обрыва на «3 дня»).
     * Новизна поднимает свежие обзоры на ~1–2 суток.
     * log от всех лайков не даёт «классике» исчезнуть мгновенно, но и не держит топ вечно.
     */
    private function applyPopularOrdering($query): void
    {
        $driver = DB::getDriverName();
        // Литерал вместо bindings: CASE WHEN дублирует возраст и ломает число `?` на MySQL.
        $nowSql = DB::connection()->getPdo()->quote(now()->toDateTimeString());

        if ($driver === 'sqlite') {
            $likeAgeHours = "(julianday({$nowSql}) - julianday(showcase_likes.created_at)) * 24.0";
            $postAgeHours = "(julianday({$nowSql}) - julianday(COALESCE(showcases.moderated_at, showcases.created_at))) * 24.0";
        } else {
            $likeAgeHours = "TIMESTAMPDIFF(SECOND, showcase_likes.created_at, {$nowSql}) / 3600.0";
            $postAgeHours = "TIMESTAMPDIFF(SECOND, COALESCE(showcases.moderated_at, showcases.created_at), {$nowSql}) / 3600.0";
        }

        $likeAgeClamped = "CASE WHEN ({$likeAgeHours}) < 0 THEN 0 ELSE ({$likeAgeHours}) END";
        $postAgeClamped = "CASE WHEN ({$postAgeHours}) < 0 THEN 0 ELSE ({$postAgeHours}) END";

        $scoreSql = "
            (
                SELECT COALESCE(SUM(EXP(-({$likeAgeClamped}) / 36.0)), 0)
                FROM showcase_likes
                WHERE showcase_likes.showcase_id = showcases.id
            )
            + (2.0 / POW(({$postAgeClamped}) + 12.0, 0.8))
            + (0.15 * LN(1 + COALESCE(showcases.likes_count, 0)))
        ";

        $query->orderByRaw("({$scoreSql}) DESC")
            ->orderByDesc('id');
    }

    /**
     * 70% popular-score + 30% latest, без дублей.
     * Свежие равномерно вплетены в ряд (не свалены в хвост), чтобы их реально видели.
     *
     * @param  array<string, mixed>  $with
     * @return \Illuminate\Support\Collection<int, Showcase>
     */
    private function mixPopularWithLatest(int $limit, ?int $watchfaceId, array $with)
    {
        $popularLimit = (int) max(1, round($limit * 0.7));
        $latestLimit = max(0, $limit - $popularLimit);

        $popularQuery = Showcase::query()->approved()->with($with);
        if ($watchfaceId) {
            $popularQuery->where('watchface_id', $watchfaceId);
        }
        $this->applyPopularOrdering($popularQuery);
        $popular = $popularQuery->limit($popularLimit)->get()->values();

        if ($latestLimit <= 0) {
            return $popular;
        }

        $excludeIds = $popular->pluck('id')->all();
        $latestQuery = Showcase::query()
            ->approved()
            ->with($with)
            ->whereNotIn('id', $excludeIds)
            ->where(function ($q) {
                $q->where('moderated_at', '>=', now()->subDays(14))
                    ->orWhere(function ($q2) {
                        $q2->whereNull('moderated_at')
                            ->where('created_at', '>=', now()->subDays(14));
                    });
            })
            ->orderByDesc('id');
        if ($watchfaceId) {
            $latestQuery->where('watchface_id', $watchfaceId);
        }
        $latest = $latestQuery->limit($latestLimit)->get()->values();

        if ($latest->isEmpty()) {
            $extraQuery = Showcase::query()
                ->approved()
                ->with($with)
                ->whereNotIn('id', $excludeIds);
            if ($watchfaceId) {
                $extraQuery->where('watchface_id', $watchfaceId);
            }
            $this->applyPopularOrdering($extraQuery);

            return $popular->concat($extraQuery->limit($latestLimit)->get())->values();
        }

        return $this->interleaveLatestIntoPopular($popular, $latest, $limit);
    }

    /**
     * Вплетает latest на равномерных позициях (первый слот всегда хит, если есть).
     *
     * @param  \Illuminate\Support\Collection<int, Showcase>  $popular
     * @param  \Illuminate\Support\Collection<int, Showcase>  $latest
     * @return \Illuminate\Support\Collection<int, Showcase>
     */
    private function interleaveLatestIntoPopular($popular, $latest, int $limit)
    {
        $freshN = min($latest->count(), $limit);
        $hitN = min($popular->count(), max(0, $limit - $freshN));

        $freshAt = [];
        for ($i = 0; $i < $freshN; $i++) {
            $pos = (int) floor((($i + 1) * $limit) / ($freshN + 1));
            $pos = max(1, min($limit - 1, $pos));
            while (isset($freshAt[$pos]) && $pos < $limit - 1) {
                $pos++;
            }
            // Не вытесняем позицию 0
            if ($pos === 0) {
                $pos = 1;
            }
            $freshAt[$pos] = true;
        }

        $out = collect();
        $pi = 0;
        $li = 0;
        for ($pos = 0; $pos < $limit; $pos++) {
            if (isset($freshAt[$pos]) && $li < $freshN) {
                $out->push($latest[$li++]);
            } elseif ($pi < $hitN) {
                $out->push($popular[$pi++]);
            } elseif ($li < $freshN) {
                $out->push($latest[$li++]);
            } elseif ($pi < $popular->count()) {
                $out->push($popular[$pi++]);
            }
        }

        return $out->values();
    }

    /**
     * @param  list<int|string>  $showcaseIds
     * @return list<int>
     */
    private function likedIdsForUser($user, array $showcaseIds): array
    {
        if (! $user || empty($showcaseIds)) {
            return [];
        }

        return ShowcaseLike::query()
            ->where('user_id', $user->id)
            ->whereIn('showcase_id', $showcaseIds)
            ->pluck('showcase_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Уникальный просмотр с одного IP/пользователя раз в 6 часов.
     */
    private function recordView(Showcase $showcase, Request $request): bool
    {
        $user = $request->user() ?? Auth::guard('sanctum')->user();
        $viewerKey = $user ? 'u'.$user->id : 'ip'.sha1((string) $request->ip());
        $cacheKey = 'showcase_view:'.$showcase->id.':'.$viewerKey;

        if (Cache::has($cacheKey)) {
            return false;
        }

        Cache::put($cacheKey, 1, now()->addHours(6));
        $showcase->increment('views_count');

        return true;
    }

    private function watchfaceIconUrl(?\App\Models\Watchface $watchface, Request $request): ?string
    {
        if (! $watchface) {
            return null;
        }

        $iconFile = $watchface->relationLoaded('files')
            ? $watchface->files->first()
            : $watchface->files()->where('type', 'icon')->with('upload')->first();

        if (! $iconFile?->upload) {
            return null;
        }

        $filename = $iconFile->upload->optimized_filename
            ?: $iconFile->upload->thumbnail_filename
            ?: $iconFile->upload->filename;

        return $filename ? $this->uploadUrl($filename, $request) : null;
    }

    private function uploadUrl(string $filename, Request $request): string
    {
        return $this->publicBaseUrl($request).'/storage/uploads/'.$filename;
    }

    private function publicBaseUrl(Request $request): string
    {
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
        if ($request->header('X-Forwarded-Proto') === 'https'
            || $request->isSecure()
            || str_contains((string) $host, 'watchapps.ru')) {
            $protocol = 'https';
        } elseif ($request->header('X-Forwarded-Proto') === 'http') {
            $protocol = 'http';
        }

        if (str_contains((string) $host, 'dev.watchapps.ru')) {
            return 'https://dev.watchapps.ru';
        }
        if (str_contains((string) $host, 'watchapps.ru')) {
            return 'https://watchapps.ru';
        }

        $port = $request->getPort();

        return $protocol.'://'.$host.($port && $port !== 80 && $port !== 443 ? ':'.$port : '');
    }
}
