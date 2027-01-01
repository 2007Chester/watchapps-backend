<?php

namespace App\Http\Controllers;

use App\Models\ConstructorAsset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConstructorAssetController extends Controller
{
    /**
     * GET /api/constructor/assets
     * Каталог активных ассетов для Android-конструктора.
     * VIP-ассеты отдаются всем с флагом requires_vip (выбор без VIP блокируется на клиенте).
     */
    public function index(Request $request): JsonResponse
    {
        $query = ConstructorAsset::query()
            ->where('is_active', true)
            ->orderBy('type')
            // Свободные первыми, VIP с бейджем — всегда в конце.
            ->orderBy('requires_vip')
            ->orderBy('sort_order')
            ->orderBy('id');

        $type = $request->query('type');
        if (is_string($type) && $type !== '' && in_array($type, ConstructorAsset::TYPES, true)) {
            $query->where('type', $type);
        }

        $items = $query->get()->map(fn (ConstructorAsset $asset) => $asset->toCatalogArray())->values();

        return response()->json(['items' => $items]);
    }
}
