<?php

namespace App\Http\Controllers;

use App\Models\Upload;
use App\Models\WatchfaceFile;
use App\Services\WatchfaceConstructorCompilerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AdminWatchfaceConstructorController extends Controller
{
    private const STORAGE_DIR = 'watchface-constructor';

    /**
     * Список сохранённых проектов конструктора.
     */
    public function list(Request $request): JsonResponse
    {
        $files = Storage::disk('local')->files(self::STORAGE_DIR);
        $list = [];
        foreach ($files as $path) {
            if (! str_ends_with($path, '.json')) {
                continue;
            }
            $basename = basename($path, '.json');
            $list[] = [
                'id' => $basename,
                'name' => str_replace('_', ' ', $basename),
            ];
        }
        usort($list, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return response()->json(['items' => $list]);
    }

    /**
     * Загрузить один проект по id (имя файла без .json).
     */
    public function load(Request $request, string $id): JsonResponse
    {
        $safeId = preg_replace('/[^a-z0-9_-]/i', '_', $id);
        $path = self::STORAGE_DIR.'/'.$safeId.'.json';
        if (! Storage::disk('local')->exists($path)) {
            return response()->json(['error' => 'Проект не найден'], 404);
        }
        $content = Storage::disk('local')->get($path);
        $design = json_decode($content, true);
        if (! is_array($design)) {
            return response()->json(['error' => 'Неверный формат проекта'], 400);
        }

        return response()->json(['design' => $design]);
    }

    /**
     * Сохранить проект конструктора (JSON дизайна) и при необходимости вернуть данные для скачивания.
     */
    public function save(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'design' => ['required', 'array'],
        ]);

        $name = $data['name'] ?? 'watchface-'.date('Y-m-d-His');
        $design = $data['design'];
        $filename = self::STORAGE_DIR.'/'.preg_replace('/[^a-z0-9_-]/i', '_', $name).'.json';
        Storage::disk('local')->put($filename, json_encode($design, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return response()->json([
            'message' => 'Проект сохранён',
            'filename' => $filename,
        ]);
    }

    /**
     * Скомпилировать дизайн в WFF (code-less APK container).
     * Формирует WFF-архив (zip-контейнер) с metadata/manifest/watchface.json
     * и возвращает публичную ссылку на скачивание.
     */
    public function compile(Request $request, WatchfaceConstructorCompilerService $compiler): JsonResponse
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'design' => ['required', 'array'],
        ]);

        $design = $data['design'];
        $name = $data['name'] ?? 'constructor-'.date('Y-m-d-His');

        // Сохраняем конфиг дизайна как артефакт сборки.
        $configPath = 'watchface-constructor/builds/'.preg_replace('/[^a-z0-9_-]/i', '_', $name).'.json';
        Storage::disk('local')->put($configPath, json_encode($design, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        $template = WatchfaceFile::query()
            ->with(['normalizedUpload', 'upload', 'watchface'])
            ->whereIn('type', ['wff', 'apk'])
            ->where(function ($q) {
                $q->whereDoesntHave('watchface', fn ($w) => $w->where('is_constructor_work', true))
                    ->orWhereNull('watchface_id');
            })
            ->orderByRaw("CASE WHEN validation_status = 'valid' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->first();

        if (! $template) {
            $template = WatchfaceFile::query()
                ->with(['normalizedUpload', 'upload'])
                ->whereIn('type', ['wff', 'apk'])
                ->orderByRaw("CASE WHEN validation_status = 'valid' THEN 0 ELSE 1 END")
                ->orderByDesc('id')
                ->first();
        }

        if (! $template) {
            return response()->json([
                'success' => false,
                'message' => 'Не найден шаблонный циферблат (WFF/APK) в базе. Сначала загрузите хотя бы один рабочий файл циферблата.',
            ], 422);
        }

        $sourceUpload = $template->normalizedUpload ?: $template->upload;
        if (! $sourceUpload) {
            return response()->json([
                'success' => false,
                'message' => 'У выбранного шаблонного циферблата отсутствует файл загрузки.',
            ], 422);
        }

        $sourcePath = Storage::disk('public')->path('uploads/'.$sourceUpload->filename);
        if (! is_file($sourcePath)) {
            return response()->json([
                'success' => false,
                'message' => 'Файл шаблонного циферблата не найден на диске.',
            ], 422);
        }

        $compiled = $compiler->compile($design, (string) $name, $sourcePath);
        if (! (bool) ($compiled['success'] ?? false)) {
            $errors = $compiled['errors'] ?? [];

            return response()->json([
                'success' => false,
                'message' => 'Не удалось собрать APK из дизайна конструктора.',
                'errors' => is_array($errors) ? $errors : [],
            ], 500);
        }

        $compiledApkPath = (string) ($compiled['apk_path'] ?? '');
        $binary = $compiledApkPath !== '' ? @file_get_contents($compiledApkPath) : false;
        if ($binary === false) {
            return response()->json([
                'success' => false,
                'message' => 'Сборка завершилась, но не удалось прочитать итоговый APK.',
            ], 500);
        }

        $safeName = preg_replace('/[^a-z0-9_-]/i', '_', $name);
        $buildStamp = date('Ymd_His');
        $apkFilename = $buildStamp.'_constructor_'.$safeName.'.apk';
        $publicPath = 'uploads/'.$apkFilename;

        Storage::disk('public')->put($publicPath, $binary);

        $upload = Upload::create([
            'filename' => $apkFilename,
            'original_name' => $safeName.'.apk',
            'mime' => 'application/vnd.android.package-archive',
            'size' => strlen($binary),
            'user_id' => $request->user()->id ?? null,
        ]);

        $downloadUrl = url('/storage/'.$publicPath);

        return response()->json([
            'success' => true,
            'message' => 'APK циферблата успешно собран из дизайна конструктора и готов к скачиванию.',
            'config_path' => $configPath,
            'wff_filename' => $apkFilename,
            'wff_url' => $downloadUrl,
            'upload_id' => $upload->id,
            'template_watchface_file_id' => $template->id,
            'compile_used_resources' => $compiled['used_resources'] ?? [],
        ]);
    }
}
