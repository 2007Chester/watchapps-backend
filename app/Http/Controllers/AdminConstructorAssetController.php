<?php

namespace App\Http\Controllers;

use App\Models\ConstructorAsset;
use App\Services\ConstructorBackgroundNormalizer;
use App\Services\ConstructorHandNormalizer;
use App\Services\ConstructorHandSetPreviewComposer;
use App\Services\ConstructorIconNormalizer;
use App\Services\ConstructorIndicesNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminConstructorAssetController extends Controller
{
    public function __construct(
        private readonly ConstructorBackgroundNormalizer $backgroundNormalizer,
        private readonly ConstructorIconNormalizer $iconNormalizer,
        private readonly ConstructorIndicesNormalizer $indicesNormalizer,
        private readonly ConstructorHandNormalizer $handNormalizer,
        private readonly ConstructorHandSetPreviewComposer $handSetPreviewComposer
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = ConstructorAsset::query()
            ->orderBy('type')
            ->orderBy('requires_vip')
            ->orderBy('sort_order')
            ->orderBy('id');

        $type = $request->query('type');
        if (is_string($type) && $type !== '' && in_array($type, ConstructorAsset::TYPES, true)) {
            $query->where('type', $type);
        }

        $items = $query->get()->map(fn (ConstructorAsset $asset) => $this->format($asset))->values();

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request);
        $data = $this->normalizeCatalogImageUrls($data);

        $name = $this->resolveAssetName($data['type'], $data['name'] ?? null);
        $slug = $data['slug'] ?? Str::slug($name);
        if ($slug === '' || $slug === null) {
            $slug = ($data['type'] ?? 'asset').'-'.Str::lower(Str::random(6));
        }
        $slug = $this->ensureUniqueSlug((string) $slug);

        $sortOrder = array_key_exists('sort_order', $data)
            ? (int) $data['sort_order']
            : ((int) ConstructorAsset::where('type', $data['type'])->max('sort_order') + 1);

        $asset = ConstructorAsset::create([
            'type' => $data['type'],
            'subtype' => $data['subtype'] ?? null,
            'name' => $name,
            'slug' => $slug,
            'file_url' => $data['file_url'],
            'preview_url' => $data['preview_url'] ?? null,
            'upload_id' => $data['upload_id'] ?? null,
            'meta' => $data['meta'] ?? null,
            'sort_order' => $sortOrder,
            'is_active' => $data['is_active'] ?? true,
            'requires_vip' => $data['requires_vip'] ?? false,
        ]);

        return response()->json([
            'success' => true,
            'item' => $this->format($asset),
        ], 201);
    }

    public function update(Request $request, ConstructorAsset $constructorAsset): JsonResponse
    {
        $data = $this->validatePayload($request, $constructorAsset, partial: true);

        $payload = [];
        foreach (['type', 'subtype', 'name', 'file_url', 'preview_url', 'upload_id', 'meta', 'sort_order', 'is_active', 'requires_vip'] as $key) {
            if (array_key_exists($key, $data)) {
                $payload[$key] = $data[$key];
            }
        }
        if (array_key_exists('slug', $data)) {
            $payload['slug'] = $this->ensureUniqueSlug($data['slug'], $constructorAsset->id);
        }

        $effectiveType = $payload['type'] ?? $constructorAsset->type;
        if (in_array($effectiveType, [
            ConstructorAsset::TYPE_BACKGROUND,
            ConstructorAsset::TYPE_ICON,
            ConstructorAsset::TYPE_INDICES,
            ConstructorAsset::TYPE_HAND,
        ], true)) {
            if (array_key_exists('file_url', $payload) || array_key_exists('preview_url', $payload)
                || array_key_exists('meta', $payload)
                || (($payload['type'] ?? null) !== null && $payload['type'] !== $constructorAsset->type)
            ) {
                $payload = $this->normalizeCatalogImageUrls(array_merge(
                    [
                        'type' => $effectiveType,
                        'subtype' => $payload['subtype'] ?? $constructorAsset->subtype,
                        'file_url' => $payload['file_url'] ?? $constructorAsset->file_url,
                        'meta' => $payload['meta'] ?? $constructorAsset->meta,
                    ],
                    $payload
                ));
            }
        }

        $constructorAsset->update($payload);

        return response()->json([
            'success' => true,
            'item' => $this->format($constructorAsset->fresh()),
        ]);
    }

    public function destroy(ConstructorAsset $constructorAsset): JsonResponse
    {
        $constructorAsset->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Нормализация file_url/preview_url для фонов, иконок и индексов.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeCatalogImageUrls(array $data): array
    {
        $type = $data['type'] ?? null;
        if ($type === ConstructorAsset::TYPE_BACKGROUND) {
            return $this->applyNormalizer(
                $data,
                fn (string $url) => $this->backgroundNormalizer->normalizeToCatalogUrl($url),
                'Не удалось обработать фон: нужен JPG/PNG/WebP, результат — круг 450×450.'
            );
        }
        if ($type === ConstructorAsset::TYPE_ICON) {
            return $this->applyNormalizer(
                $data,
                fn (string $url) => $this->iconNormalizer->normalizeToCatalogUrl($url),
                'Не удалось обработать иконку: нужен JPG/PNG/WebP, результат — PNG 50×50 с прозрачностью.'
            );
        }
        if ($type === ConstructorAsset::TYPE_INDICES) {
            return $this->applyNormalizer(
                $data,
                fn (string $url) => $this->indicesNormalizer->normalizeToCatalogUrl($url),
                'Не удалось обработать индексы: нужен JPG/PNG/WebP, результат — PNG 450×450 с прозрачностью.'
            );
        }
        if ($type === ConstructorAsset::TYPE_HAND) {
            $subtype = $data['subtype'] ?? null;
            // Набор: час/мин/сек уже нормализованы в normalizeHandSetPayload; file_url — композит.
            if ($subtype === 'set') {
                return $data;
            }

            $size = $subtype === 'other'
                ? ConstructorHandNormalizer::SIZE_OTHER
                : ConstructorHandNormalizer::SIZE;
            $error = $subtype === 'other'
                ? 'Не удалось обработать стрелку «Другая»: нужен JPG/PNG/WebP, результат — PNG 150×150 на прозрачной подложке.'
                : 'Не удалось обработать стрелку: нужен JPG/PNG/WebP, результат — PNG 450×450 на прозрачной подложке.';

            return $this->applyNormalizer(
                $data,
                fn (string $url) => $this->handNormalizer->normalizeToCatalogUrl($url, $size),
                $error
            );
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  callable(string): (?string)  $normalize
     * @return array<string, mixed>
     */
    private function applyNormalizer(array $data, callable $normalize, string $errorMessage): array
    {
        if (! array_key_exists('file_url', $data) || ! is_string($data['file_url']) || trim($data['file_url']) === '') {
            return $data;
        }

        $normalized = $normalize($data['file_url']);
        if ($normalized === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'file_url' => [$errorMessage],
            ]);
        }

        $data['file_url'] = $normalized;
        $preview = $data['preview_url'] ?? null;
        if (! is_string($preview) || trim($preview) === '') {
            $data['preview_url'] = $normalized;
        } else {
            $previewNorm = $normalize($preview);
            $data['preview_url'] = $previewNorm ?? $normalized;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, ?ConstructorAsset $existing = null, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $rules = [
            'type' => [$required, 'string', Rule::in(ConstructorAsset::TYPES)],
            'subtype' => ['nullable', 'string', 'max:64'],
            'name' => [$partial ? 'sometimes' : 'nullable', 'string', 'max:255'],
            'slug' => [
                $partial ? 'sometimes' : 'nullable',
                'string',
                'max:255',
                'alpha_dash',
                Rule::unique('constructor_assets', 'slug')->ignore($existing?->id),
            ],
            // Для набора стрелок file_url может подставиться из hour_url.
            'file_url' => [$partial ? 'sometimes' : 'nullable', 'string', 'max:2048'],
            'preview_url' => ['nullable', 'string', 'max:2048'],
            'hour_url' => ['nullable', 'string', 'max:2048'],
            'minute_url' => ['nullable', 'string', 'max:2048'],
            'second_url' => ['nullable', 'string', 'max:2048'],
            'upload_id' => ['nullable', 'integer', 'exists:uploads,id'],
            'meta' => ['nullable', 'array'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'requires_vip' => ['nullable', 'boolean'],
        ];

        $data = $request->validate($rules);

        $type = $data['type'] ?? $existing?->type;
        if (($type === ConstructorAsset::TYPE_HAND) && array_key_exists('subtype', $data) && $data['subtype'] !== null) {
            if (! in_array($data['subtype'], ConstructorAsset::HAND_SUBTYPES, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'subtype' => ['Для стрелки допустимо: hour, minute, second, set, other'],
                ]);
            }
        }

        $data = $this->normalizeHandSetPayload($data, $existing, $type);

        if (! $partial) {
            $fileUrl = trim((string) ($data['file_url'] ?? ''));
            if ($fileUrl === '') {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'file_url' => ['Укажите файл ассета.'],
                ]);
            }
        }

        return $data;
    }

    /**
     * Набор стрелок: три отдельных URL → meta.hour_url / minute_url / second_url.
     * file_url = часовая (для превью в каталоге), если не задан явно.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeHandSetPayload(array $data, ?ConstructorAsset $existing, mixed $type): array
    {
        if ($type !== ConstructorAsset::TYPE_HAND) {
            return $data;
        }

        $subtype = $data['subtype'] ?? $existing?->subtype;
        if ($subtype !== 'set') {
            return $data;
        }

        // Partial update только флагов (VIP / active / name…) — не пересобираем композит.
        $touchesSetFiles = array_key_exists('meta', $data)
            || array_key_exists('file_url', $data)
            || array_key_exists('preview_url', $data)
            || array_key_exists('hour_url', $data)
            || array_key_exists('minute_url', $data)
            || array_key_exists('second_url', $data)
            || (
                array_key_exists('subtype', $data)
                && ($data['subtype'] ?? null) !== ($existing?->subtype)
            );
        if ($existing !== null && ! $touchesSetFiles) {
            return $data;
        }

        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $existingMeta = is_array($existing?->meta) ? $existing->meta : [];

        $hour = $this->pickHandSetUrl($data, $meta, $existingMeta, ConstructorAsset::HAND_SET_META_HOUR, 'hour_url');
        $minute = $this->pickHandSetUrl($data, $meta, $existingMeta, ConstructorAsset::HAND_SET_META_MINUTE, 'minute_url');
        $second = $this->pickHandSetUrl($data, $meta, $existingMeta, ConstructorAsset::HAND_SET_META_SECOND, 'second_url');

        $errors = [];
        if ($hour === null || $hour === '') {
            $errors[ConstructorAsset::HAND_SET_META_HOUR] = ['Для набора нужна часовая стрелка (hour_url).'];
        }
        if ($minute === null || $minute === '') {
            $errors[ConstructorAsset::HAND_SET_META_MINUTE] = ['Для набора нужна минутная стрелка (minute_url).'];
        }
        if ($second === null || $second === '') {
            $errors[ConstructorAsset::HAND_SET_META_SECOND] = ['Для набора нужна секундная стрелка (second_url).'];
        }
        if ($errors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }

        $normError = 'Не удалось обработать стрелку: нужен JPG/PNG/WebP, результат — PNG 450×450 на прозрачной подложке.';
        $hourNorm = $this->handNormalizer->normalizeToCatalogUrl($hour);
        $minuteNorm = $this->handNormalizer->normalizeToCatalogUrl($minute);
        $secondNorm = $this->handNormalizer->normalizeToCatalogUrl($second);
        if ($hourNorm === null || $minuteNorm === null || $secondNorm === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                ConstructorAsset::HAND_SET_META_HOUR => [$normError],
            ]);
        }
        $hour = $hourNorm;
        $minute = $minuteNorm;
        $second = $secondNorm;

        $meta[ConstructorAsset::HAND_SET_META_HOUR] = $hour;
        $meta[ConstructorAsset::HAND_SET_META_MINUTE] = $minute;
        $meta[ConstructorAsset::HAND_SET_META_SECOND] = $second;
        $data['meta'] = $meta;

        $customPreview = trim((string) ($data['preview_url'] ?? ''));
        $composite = $this->handSetPreviewComposer->composeToCatalogUrl($hour, $minute, $second);
        if ($composite !== null) {
            // Превью каталога — все три стрелки на 10:08:36; отдельные PNG остаются в meta.
            $data['file_url'] = $composite;
            if ($customPreview === '') {
                $data['preview_url'] = $composite;
            }
        } else {
            $fileUrl = trim((string) ($data['file_url'] ?? ''));
            if ($fileUrl === '') {
                $data['file_url'] = $hour;
            }
        }

        unset($data['hour_url'], $data['minute_url'], $data['second_url']);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $existingMeta
     */
    private function pickHandSetUrl(
        array $data,
        array $meta,
        array $existingMeta,
        string $metaKey,
        string $topLevelKey
    ): ?string {
        foreach ([
            $data[$topLevelKey] ?? null,
            $meta[$metaKey] ?? null,
            $existingMeta[$metaKey] ?? null,
        ] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * Автоимя: «Фон 3», «Иконка 1»… если название не передано.
     */
    private function resolveAssetName(string $type, mixed $provided): string
    {
        $name = is_string($provided) ? trim($provided) : '';
        if ($name !== '') {
            return $name;
        }

        $labels = [
            ConstructorAsset::TYPE_BACKGROUND => 'Фон',
            ConstructorAsset::TYPE_INDICES => 'Индексы',
            ConstructorAsset::TYPE_ICON => 'Иконка',
            ConstructorAsset::TYPE_HAND => 'Стрелка',
            ConstructorAsset::TYPE_FONT => 'Шрифт',
        ];
        $label = $labels[$type] ?? 'Ассет';
        $n = (int) ConstructorAsset::where('type', $type)->count() + 1;

        return $label.' '.$n;
    }

    private function ensureUniqueSlug(string $slug, ?int $ignoreId = null): string
    {
        $base = $slug;
        $i = 1;
        while (
            ConstructorAsset::query()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = $base.'-'.$i;
            $i++;
        }

        return $slug;
    }

    /**
     * @return array<string, mixed>
     */
    private function format(ConstructorAsset $asset): array
    {
        return array_merge($asset->toCatalogArray(), [
            'upload_id' => $asset->upload_id,
            'created_at' => $asset->created_at?->toIso8601String(),
            'updated_at' => $asset->updated_at?->toIso8601String(),
        ]);
    }
}
