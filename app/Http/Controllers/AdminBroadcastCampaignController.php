<?php

namespace App\Http\Controllers;

use App\Models\BroadcastCampaign;
use App\Models\Watchface;
use App\Services\EditorChoiceBroadcastService;
use Illuminate\Http\Request;

class AdminBroadcastCampaignController extends Controller
{
    public function index(Request $request, EditorChoiceBroadcastService $service)
    {
        $perPage = min(50, max(1, (int) $request->query('per_page', 20)));

        $paginator = BroadcastCampaign::query()
            ->with(['watchface.developer', 'watchface.translations', 'createdByAdmin'])
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = collect($paginator->items())
            ->map(fn (BroadcastCampaign $c) => $service->formatCampaign($c))
            ->values()
            ->all();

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

    public function show(int $id, EditorChoiceBroadcastService $service)
    {
        $campaign = BroadcastCampaign::query()
            ->with(['watchface.developer', 'watchface.translations', 'watchface.files.upload', 'createdByAdmin'])
            ->findOrFail($id);

        return response()->json([
            'campaign' => $service->formatCampaign($campaign),
        ]);
    }

    public function sendEditorChoice(Request $request, EditorChoiceBroadcastService $service)
    {
        $validated = $request->validate([
            'watchface_id' => ['required', 'integer', 'exists:watchfaces,id'],
        ]);

        $watchface = Watchface::query()
            ->with(['files.upload', 'developer', 'translations'])
            ->findOrFail($validated['watchface_id']);

        $result = $service->send($watchface, $request->user());

        $status = ($result['success'] ?? false) ? 200 : 422;

        return response()->json($result, $status);
    }
}
