<?php

namespace App\Http\Controllers;

use App\Support\WatchfaceInstallAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminInstallSettingController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json([
            'enabled' => WatchfaceInstallAccess::installAllEnabled($request->user()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        WatchfaceInstallAccess::setInstallAll($request->user(), $request->boolean('enabled'));

        return $this->show($request);
    }
}
