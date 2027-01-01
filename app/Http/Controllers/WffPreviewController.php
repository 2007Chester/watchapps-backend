<?php

namespace App\Http\Controllers;

use App\Jobs\RenderWffPreview;
use App\Models\Upload;
use App\Services\AnimatedIcon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

final class WffPreviewController extends Controller
{
    // Never edit a card here. Only the normal developer save action binds a preview.
    public function __invoke(Request $request, Upload $upload)
    {
        $owner = (int) $request->user()->id;
        abort_if($request->user()->developer_banned_at || (int) $upload->user_id !== $owner, 403);
        if (! config('wff_preview.renderer') || config('queue.default') === 'sync') {
            return response()->json(['status' => 'disabled']);
        }

        $lookup = 'wff-upload:'.$owner.':'.$upload->id;
        if ($request->isMethod('post')) {
            $request->validate(['retry' => 'sometimes|boolean']);
            $path = RenderWffPreview::source($upload);
            if (! $path) {
                return response()->json(['status' => 'invalid']);
            }
            $sha = hash_file('sha256', $path);
            $key = RenderWffPreview::key($owner, $sha);
            Cache::put($lookup, $key, 86400);
            Cache::lock($key.':start', 10)->block(2, function () use ($key, $upload, $owner, $sha, $request) {
                $current = Cache::get($key);
                if (($current['status'] ?? '') === 'ready') {
                    if (Storage::disk('public')->exists('uploads/animated-icons/'.$current['name'])) {
                        return;
                    }
                    $current = null;
                }
                if ($current && (! $request->boolean('retry') || in_array($current['status'], ['queued', 'running'], true))) {
                    return;
                }
                $attempt = bin2hex(random_bytes(12));
                Cache::put($key, ['status' => 'queued', 'attempt' => $attempt], 600);
                try {
                    RenderWffPreview::dispatch((int) $upload->id, $owner, $sha, $attempt)->onQueue('wff-icons');
                } catch (\Throwable) {
                    Cache::put($key, ['status' => 'failed'], 300);
                }
            });
        }
        $key = Cache::get($lookup);
        $row = $key ? Cache::get($key) : null;
        $result = ['status' => $row['status'] ?? 'expired'];
        if ($result['status'] === 'ready') {
            $result += ['url' => AnimatedIcon::url($row['name']), 'name' => $row['name'], 'demo' => true];
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
