<?php

namespace App\Mcp;

use App\Http\Controllers\WatchfaceController;
use App\Models\Category;
use App\Models\DeveloperOfferAcceptance;
use App\Models\DeveloperOfferDocument;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfaceSale;
use App\Models\WatchfaceView;
use App\Support\WatchfaceLocale;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class Catalog
{
    public function __construct(private User $user) {}

    public function run(string $name, array $a, array $grant): array
    {
        return match ($name) {
            'categories' => Category::where('type', 'watchface')->orderBy('sort_order')->get(['id', 'name'])->toArray(),
            'list_watchfaces' => $this->search($a),
            'get_watchface' => $this->detail($this->face($a['id']), $a['include_text'] ?? false),
            'statistics' => $this->stats($a),
            'create_draft','upload_files' => $this->once($name, $a, $grant),
            'edit_draft' => $this->edit($a),
            'upload_status' => Cache::get('mcp:job:'.$this->user->id.':'.$a['job_id']) ?? throw new Problem('Job missing or expired.'),
        };
    }

    private function query()
    {
        return Watchface::where('developer_id', $this->user->id)->where('type', 'watchface')
            ->where(fn ($q) => $q->whereNull('is_constructor_work')->orWhere('is_constructor_work', false));
    }

    public function face(int $id, bool $lock = false): Watchface
    {
        return $this->query()->when($lock, fn ($q) => $q->lockForUpdate())->find($id) ?? throw new Problem('Watch face not found.');
    }

    public function draft(int $id, bool $lock = false): Watchface
    {
        $w = $this->face($id, $lock);
        Problem::check($w->status === 'draft' && ! $w->banned_at && ! $w->first_published_at, 'Only never-published, unrestricted drafts are editable.');
        if (! $w->is_free && $w->price > 0) {
            $offer = DeveloperOfferDocument::where('is_active', true)->orderByDesc('version')->first();
            Problem::check(! $offer || DeveloperOfferAcceptance::where('user_id', $this->user->id)
                ->where('developer_offer_document_id', $offer->id)->exists(), 'Review the current offer in the developer console.');
        }

        return $w;
    }

    private function search(array $a): array
    {
        $q = $this->query();
        if (isset($a['status'])) {
            $q->where('status', $a['status']);
        }
        if (isset($a['before_id'])) {
            $q->where('id', '<', $a['before_id']);
        }
        if (isset($a['search'])) {
            $s = '%'.$a['search'].'%';
            $q->where(fn ($q) => $q->where('title', 'like', $s)->orWhere('package_name', 'like', $s));
        }
        $rows = $q->orderByDesc('id')->limit(16)->get(['id', 'title', 'package_name', 'status', 'price', 'version']);
        $items = $rows->take(15)->map(fn ($w) => $w->getAttributes());

        return ['items' => $items, 'next_before_id' => $rows->count() > 15 ? $items->last()['id'] : null];
    }

    private function revision(Watchface $w): string
    {
        return hash('sha256', json_encode([$w->getAttributes(), $w->translations->firstWhere('locale', 'ru')?->getAttributes()], JSON_THROW_ON_ERROR));
    }

    private function detail(Watchface $w, bool $text = false): array
    {
        $wff = $w->files->firstWhere('type', 'wff');
        $ru = $w->translations->firstWhere('locale', 'ru');

        return $w->only(['id', 'title', 'package_name', 'version', 'status', 'price', 'is_free', 'min_sdk', 'wear_os_version']) +
            ['revision' => $this->revision($w), 'url' => OAuth::DEV.'/dev/watchfaces/'.$w->id.'/edit',
                'countries' => $w->countries->pluck('country_code'), 'categories' => $w->categories->pluck('id'),
                'files' => $w->files->countBy('type'), 'animated_icon' => (bool) $w->animated_icon,
                'wff_status' => $wff?->validation_status, 'wff_validated' => $wff?->validation_status === 'valid' && ! empty($wff->validation_token)]
             + ($text ? ['ru' => ['title' => $ru?->title ?? $w->title, 'description' => mb_substr($ru?->description ?? $w->description ?? '', 0, 12000)]] : []);
    }

    private function stats(array $a): array
    {
        validator($a, ['from' => 'date_format:Y-m-d', 'to' => 'date_format:Y-m-d|after_or_equal:from'])->validate();
        $start = Carbon::parse($a['from'], 'Europe/Moscow')->startOfDay();
        $end = Carbon::parse($a['to'], 'Europe/Moscow')->addDay()->startOfDay();
        Problem::check($start->diffInDays($end) <= 366, 'Maximum period is 366 days.');
        $q = $this->query();
        if (isset($a['id'])) {
            $q->whereKey($this->face($a['id'])->id);
        }
        $ids = $q->pluck('title', 'id');
        $filter = fn ($model, $date = 'created_at') => $model->whereIn('watchface_id', $ids->keys())->where($date, '>=', $start)->where($date, '<', $end);
        $sales = $filter(WatchfaceSale::active()->withoutAdminGrants()->where('developer_id', $this->user->id))
            ->selectRaw('watchface_id, count(*) as sales, sum(coalesce(developer_revenue, price * ?)) as revenue', [1 - config('watchapps.platform_fee', 0.3)])
            ->groupBy('watchface_id')->orderByDesc('revenue')->get();

        return Arr::only($a, ['from', 'to', 'id']) + ['timezone' => 'Europe/Moscow', 'faces' => $ids->count(),
            'views' => $filter(WatchfaceView::query())->count(), 'downloads' => $filter(WatchfaceDownload::excludingBloggers())->count(),
            'installs' => $filter(WatchfaceInstallation::excludingBloggers()->where('status', 'installed'), 'updated_at')->count(),
            'sales' => $sales->sum('sales'), 'developer_rub' => round($sales->sum('revenue'), 2),
            'top' => $sales->take(5)->map(fn ($s) => ['id' => $s->watchface_id, 'title' => $ids[$s->watchface_id], 'sales' => $s->sales, 'developer_rub' => round($s->revenue, 2)])];
    }

    private function once(string $name, array $a, array $grant): array
    {
        $key = 'mcp:request:'.$this->user->id.':'.$name.':'.hash('sha256', $a['request_key']);
        $copy = $a;
        if (isset($a['files'])) {
            $copy['files'] = array_column($a['files'], 'file_id');
        }
        ksort($copy);
        $hash = hash('sha256', json_encode($copy, JSON_THROW_ON_ERROR));

        return Cache::lock($key.':lock', 90)->block(3, function () use ($key, $hash, $name, $a, $grant) {
            if ($old = Cache::get($key)) {
                Problem::check($old['hash'] === $hash, 'Request key used with different arguments.');

                return isset($old['id']) ? $this->detail($this->face($old['id'])) : ['job_id' => $old['job_id']];
            }
            if ($name === 'create_draft') {
                $w = $this->create($a);
                Cache::put($key, ['hash' => $hash, 'id' => $w->id], 86400);

                return $this->detail($w);
            }
            $w = $this->draft($a['id']);
            UploadJob::checkSlot($w, $a);
            $job = bin2hex(random_bytes(16));
            $status = 'mcp:job:'.$this->user->id.':'.$job;
            Cache::put($status, ['state' => 'queued', 'id' => $w->id], 900);
            dispatch(new UploadJob($grant, $a, $status))->onQueue('default');
            Cache::put($key, ['hash' => $hash, 'job_id' => $job], 86400);

            return ['job_id' => $job];
        });
    }

    public static function request(User $u, array $data, array $files = []): Request
    {
        $req = Request::create('/api/dev/watchfaces', 'POST', $data, [], $files, ['HTTP_ACCEPT' => 'application/json']);

        return $req->setUserResolver(fn () => $u);
    }

    private function create(array $a): Watchface
    {
        Problem::check(Category::where('type', 'watchface')->whereKey($a['category_id'])->exists(), 'Unknown category.');
        $text = array_map('trim', Arr::only($a, ['title', 'description']));
        $req = self::request($this->user, $text + ['type' => 'watchface', 'categories' => [$a['category_id']],
            'price' => $a['price_rub'], 'is_free' => $a['price_rub'] === 0, 'price_currency' => 'RUB',
            'translations' => ['ru' => $text], 'countries' => WatchfaceLocale::CIS_COUNTRIES]);

        return DB::transaction(function () use ($req) {
            $res = app(WatchfaceController::class)->store($req);
            Problem::check($res->isSuccessful(), $res->getData(true)['message'] ?? 'Check price and account settings.');

            return $this->face($res->getData(true)['watchface']['id']);
        });
    }

    private function edit(array $a): array
    {
        $patch = array_map('trim', Arr::only($a, ['title', 'description']));
        Problem::check($patch !== [], 'Provide title or description.');

        return DB::transaction(function () use ($a, $patch) {
            $w = $this->draft($a['id'], true);
            Problem::check(hash_equals($this->revision($w), $a['revision']), 'Draft changed. Read the current revision.');
            Problem::check(! $w->countries()->whereNotIn('country_code', WatchfaceLocale::CIS_COUNTRIES)->exists(), 'Use the console for multi-market drafts.');
            $w->translations()->updateOrCreate(['locale' => 'ru'], $patch + ($w->translations->firstWhere('locale', 'ru')?->only(['title', 'description']) ?? $w->only(['title', 'description'])));
            $w->update($patch);

            return $this->detail($w->fresh());
        });
    }
}
