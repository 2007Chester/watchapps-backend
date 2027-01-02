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
            'list_reviews','list_review_reports','reply_to_review','delete_review_reply','report_review' => (new Reviews($this->user))->run($name, $a),
            'categories' => $this->categories()->orderBy('sort_order')->get(['id', 'name'])->toArray(),
            'list_watchfaces' => $this->search($a),
            'get_watchface' => $this->detail($this->face($a['id']), $a['include_text'] ?? false),
            'statistics' => $this->stats($a),
            'create_draft','import_watchface','upload_files' => $this->once($name, $a, $grant),
            'edit_draft' => $this->edit($a),
            'upload_status' => Cache::get('mcp:job:'.$this->user->id.':'.$a['job_id']) ?? throw new Problem('Job missing or expired.'),
        };
    }

    private function categories()
    {
        return Category::where('type', 'watchface')->whereNotIn('slug', ['popular', 'new', 'discounts', 'free', 'populars'])
            ->whereNotIn('name', ['Популярные', 'Новинки', 'Скидки', 'Бесплатные']);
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
            $this->checkPaid();
        }

        return $w;
    }

    private function checkPaid(): void
    {
        Problem::check($this->user->payment_approved_by_admin && is_array($this->user->payment_details) && count($this->user->payment_details) > 0,
            'Платные модели требуют одобренных администратором платёжных данных.');
        $offer = DeveloperOfferDocument::where('is_active', true)->orderByDesc('version')->first();
        Problem::check(! $offer || DeveloperOfferAcceptance::where('user_id', $this->user->id)
            ->where('developer_offer_document_id', $offer->id)->exists(), 'Review the current offer in the developer console.');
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

    public function detail(Watchface $w, bool $text = false): array
    {
        $wff = $w->files->firstWhere('type', 'wff');
        $ru = $w->translations->firstWhere('locale', 'ru');

        $counts = Bundle::counts($w);
        $missing = [];
        foreach (['title' => filled($w->title), 'description' => filled($w->description), 'category' => $w->categories->isNotEmpty(),
            'icon' => ! empty($counts['icon']), 'promo' => ($counts['screenshot'] ?? 0) >= 2, 'watch_screenshot' => ! empty($counts['watch_screenshot']),
            'apk' => (bool) $wff, 'wff_validation' => $wff?->validation_status === 'valid' && ! empty($wff->validation_token)] as $field => $ok) {
            if (! $ok) {
                $missing[] = $field;
            }
        }

        return $w->only(['id', 'title', 'package_name', 'version', 'status', 'price', 'price_input', 'price_currency', 'is_free', 'min_sdk', 'wear_os_version', 'discount_percent', 'discount_price']) +
            ['discount_start_at' => $w->discount_start_at?->toDateString(), 'discount_end_at' => $w->discount_end_at?->toDateString(),
                'missing_required' => $missing, 'missing_optional' => array_values(array_diff(['animated_icon', 'aod_screenshot', 'push_notification'], array_keys($counts))),
                'promo_count' => $counts['screenshot'] ?? 0, 'version_code' => $wff?->version_code] +
            ['revision' => $this->revision($w), 'url' => OAuth::DEV.'/dev/watchfaces/'.$w->id.'/edit',
                'countries' => $w->countries->pluck('country_code'), 'categories' => $w->categories->pluck('id'),
                'files' => $counts, 'animated_icon' => (bool) $w->animated_icon,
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
            if ($name === 'import_watchface') {
                $this->listing($a);
                $this->checkPackage($a['package_name']);
                Bundle::validateRequest($a);
                $a['kind'] = 'bundle';
            } else {
                $w = $this->draft($a['id']);
                UploadJob::checkSlot($w, $a);
            }
            $job = bin2hex(random_bytes(16));
            $status = 'mcp:job:'.$this->user->id.':'.$job;
            Cache::put($status, ['state' => 'queued', 'id' => $a['id'] ?? null, 'kind' => $a['kind']], 900);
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

    public function checkPackage(string $package): void
    {
        Problem::check(preg_match('/^[a-zA-Z]\\w*(?:\\.[a-zA-Z]\\w*)+$/D', $package) === 1, 'Expected package_name required.');
        $existing = $this->query()->where('package_name', $package)->first();
        if ($existing) {
            throw new Problem('Package already belongs to your card #'.$existing->id.'. Read it before continuing.');
        }
    }

    private function listing(array $a): array
    {
        Problem::check($this->categories()->whereKey($a['category_id'])->exists(), 'Unknown category.');
        $legacy = isset($a['price_rub']);
        Problem::check($legacy ? ! isset($a['price']) && ! isset($a['currency']) : isset($a['price'],$a['currency']),
            'Specify price and currency, or price_rub only.');
        $price = $a['price_rub'] ?? $a['price'];
        $currency = $a['currency'] ?? 'RUB';
        Problem::check(round($price, $currency === 'RUB' ? 0 : 2) == $price, 'Use whole RUB or at most two decimals for USD/EUR.');
        if ($price > 0) {
            $this->checkPaid();
        }
        $discount = Arr::only($a, ['discount_percent', 'discount_start_at', 'discount_end_at']);
        if ($discount) {
            Problem::check($price > 0 && count($discount) === 3, 'Discount requires a paid model, percent, start and end dates.');
            validator($discount, ['discount_start_at' => 'date_format:Y-m-d', 'discount_end_at' => 'date_format:Y-m-d|after:discount_start_at'])->validate();
        }
        $text = array_map('trim', Arr::only($a, ['title', 'description']));

        return $text + $discount + ['type' => 'watchface', 'categories' => [$a['category_id']], 'price' => $price,
            'is_free' => $price == 0, 'price_currency' => $currency, 'translations' => ['ru' => $text], 'countries' => WatchfaceLocale::CIS_COUNTRIES];
    }

    public function create(array $a): Watchface
    {
        $req = self::request($this->user, $this->listing($a));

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
