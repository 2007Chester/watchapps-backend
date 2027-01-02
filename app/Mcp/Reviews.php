<?php

namespace App\Mcp;

use App\Http\Controllers\DeveloperReviewsController;
use App\Http\Controllers\RatingController;
use App\Models\User;
use App\Models\Watchface;
use App\Models\WatchfaceRating;
use App\Models\WatchfaceRatingComplaint;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class Reviews
{
    private const PAGE = 10;

    public function __construct(private User $developer) {}

    public function run(string $name, array $args): array
    {
        return match ($name) {
            'list_reviews' => $this->reviews($args),
            'list_review_reports' => $this->reports($args),
            'reply_to_review','delete_review_reply','report_review' => $this->write($name, $args),
        };
    }

    private function faces(): Builder
    {
        return Watchface::where('developer_id', $this->developer->id)->where('type', 'watchface')
            ->where(fn ($q) => $q->whereNull('is_constructor_work')->orWhere('is_constructor_work', false));
    }

    private function scoped(Builder $query, array $a): Builder
    {
        $faces = $this->faces();
        if (isset($a['watchface_id'])) {
            $faces->whereKey($a['watchface_id']);
            Problem::check($faces->exists(), 'Watch face not found.');
        }

        return $query->whereIn('watchface_id', $faces->select('id'));
    }

    private function page(Builder $q, array $a, callable $map): array
    {
        if (isset($a['before_id'])) {
            $q->where('id', '<', $a['before_id']);
        }
        $rows = $q->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $page = $rows->take(self::PAGE);

        return ['items' => $page->map($map)->all(), 'next_before_id' => $rows->count() > self::PAGE ? $page->last()->id : null];
    }

    private function revision(WatchfaceRating $r): string
    {
        return hash('sha256', json_encode([$r->id, $r->watchface_id, $r->rating, $r->comment, $r->updated_at,
            $r->reply?->id, $r->reply?->reply, $r->reply?->updated_at, $r->complaint?->id, $r->complaint?->status], JSON_THROW_ON_ERROR));
    }

    private function relations(): array
    {
        return ['watchface:id,title', 'reply' => fn ($q) => $q->where('developer_id', $this->developer->id),
            'complaint' => fn ($q) => $q->where('developer_id', $this->developer->id)];
    }

    private function reviews(array $a): array
    {
        $q = $this->scoped(WatchfaceRating::query(), $a);
        $full = isset($a['review_id']);
        if ($full) {
            $q->whereKey($a['review_id']);
        }
        if (isset($a['rating'])) {
            $q->where('rating', $a['rating']);
        }
        if (isset($a['search'])) {
            $q->where('comment', 'like', '%'.$a['search'].'%');
        }
        if (isset($a['unanswered'])) {
            $owned = fn ($q) => $q->where('developer_id', $this->developer->id);
            if ($a['unanswered']) {
                $q->whereDoesntHave('reply', $owned);
            } else {
                $q->whereHas('reply', $owned);
            }
        }
        validator($a, ['from' => 'date_format:Y-m-d', 'to' => isset($a['from']) ? 'date_format:Y-m-d|after_or_equal:from' : 'date_format:Y-m-d'])->validate();
        if (isset($a['from'])) {
            $q->where('created_at', '>=', Carbon::parse($a['from'], 'Europe/Moscow')->startOfDay());
        }
        if (isset($a['to'])) {
            $q->where('created_at', '<', Carbon::parse($a['to'], 'Europe/Moscow')->addDay()->startOfDay());
        }
        $stars = (clone $q)->selectRaw('rating, count(*) as n')->groupBy('rating')->pluck('n', 'rating');
        $count = $stars->sum();
        $summary = ['total' => $count, 'average' => $count ? round($stars->map(fn ($n, $rating) => $n * $rating)->sum() / $count, 2) : null,
            'stars' => (object) $stars->all()];
        if ($a['summary_only'] ?? false) {
            return $summary;
        }

        return $summary + $this->page($q->with($this->relations()), $a, function ($r) use ($full) {
            $text = fn ($s) => $full || $s === null ? $s : str($s)->limit(240)->toString();

            return ['review_id' => $r->id, 'watchface_id' => $r->watchface_id, 'title' => $r->watchface->title, 'rating' => $r->rating,
                'date' => $r->created_at?->toDateString(), 'comment' => $text($r->comment), 'reply' => $text($r->reply?->reply),
                'report_status' => $r->complaint?->status] + ($full ? ['revision' => $this->revision($r)] : []);
        });
    }

    private function reports(array $a): array
    {
        $q = $this->scoped(WatchfaceRatingComplaint::where('developer_id', $this->developer->id), $a);
        if (isset($a['status'])) {
            $q->where('status', $a['status']);
        }

        return $this->page($q, $a, fn ($c) => $c->only(['id', 'watchface_id', 'rating_id', 'review_rating', 'status', 'created_at', 'resolved_at']) +
            ['reason' => mb_substr($c->reason, 0, 350), 'decision' => mb_substr($c->admin_comment ?? '', 0, 350)]);
    }

    private function write(string $name, array $a): array
    {
        return DB::transaction(function () use ($name, $a) {
            $face = $this->faces()->whereNull('banned_at')->lockForUpdate()->find($a['watchface_id']);
            Problem::check((bool) $face, 'Watch face not found or blocked.');
            $r = WatchfaceRating::where('watchface_id', $face->id)->lockForUpdate()->find($a['review_id']);
            Problem::check((bool) $r, 'Review not found for this watch face.');
            $r->load($this->relations());
            Problem::check(hash_equals($this->revision($r), $a['revision']), 'Review or reply changed. Read the review again.');
            $req = Catalog::request($this->developer, []);
            if ($name === 'report_review') {
                Problem::check(! $r->complaint, 'Complaint already submitted.');
                $req->merge(['reason' => trim($a['reason'])]);
                $res = app(DeveloperReviewsController::class)->storeComplaint($req, $r->id);
            } elseif ($name === 'delete_review_reply') {
                Problem::check((bool) $r->reply, 'No reply of yours to delete.');
                $res = app(RatingController::class)->deleteReply($req, $face->id, $r->id);
            } else {
                $reply = trim($a['reply']);
                Problem::check(! $r->replies()->where('developer_id', '!=', $this->developer->id)->exists(), 'Another developer owns this reply.');
                Problem::check($r->reply?->reply !== $reply, 'Reply already matches. No notification sent.');
                $req->merge(compact('reply'));
                $res = app(RatingController::class)->reply($req, $face->id, $r->id);
            }
            Problem::check($res->isSuccessful(), 'Action rejected by Watch Apps.');
            $r->load($this->relations());

            return ['review_id' => $r->id, 'action' => $name, 'reply_id' => $r->reply?->id, 'report_status' => $r->complaint?->status, 'revision' => $this->revision($r)];
        });
    }
}
