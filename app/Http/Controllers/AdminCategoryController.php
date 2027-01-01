<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Watchface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminCategoryController extends Controller
{
    public function index()
    {
        $categories = Category::with(['watchfaces' => function ($query) {
            $query->select('watchfaces.id', 'title', 'slug', 'status', 'price', 'is_free', 'developer_id')
                ->with(['developer:id,brand_name'])
                ->orderBy('watchface_category.position');
        }])->orderBy('sort_order')->get();

        return response()->json([
            'data' => $categories->map(fn (Category $category) => $this->transformCategory($category)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'alpha_dash', 'unique:categories,slug'],
            'type' => ['nullable', Rule::in(['watchface', 'app', 'game'])],
        ]);

        $slug = $data['slug'] ?? Str::slug($data['name']);
        $slug = $this->ensureUniqueSlug($slug);

        $sortOrder = (int) Category::max('sort_order') + 1;

        $category = Category::create([
            'name' => $data['name'],
            'slug' => $slug,
            'type' => $data['type'] ?? 'watchface',
            'sort_order' => $sortOrder,
        ]);

        return response()->json([
            'success' => true,
            'category' => $this->transformCategory($category->fresh('watchfaces')),
        ], 201);
    }

    public function update(Request $request, Category $category)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', 'alpha_dash', Rule::unique('categories', 'slug')->ignore($category->id)],
            'type' => ['sometimes', 'required', Rule::in(['watchface', 'app', 'game'])],
            'sort_order' => ['sometimes', 'required', 'integer'],
        ]);

        $payload = [];

        if (array_key_exists('name', $data)) {
            $payload['name'] = $data['name'];
        }

        if (array_key_exists('slug', $data)) {
            $payload['slug'] = $this->ensureUniqueSlug($data['slug'], $category->id);
        }

        if (array_key_exists('type', $data)) {
            $payload['type'] = $data['type'];
        }

        if (array_key_exists('sort_order', $data)) {
            $payload['sort_order'] = $data['sort_order'];
        }

        if (!empty($payload)) {
            $category->update($payload);
        }

        return response()->json([
            'success' => true,
            'category' => $this->transformCategory($category->fresh('watchfaces')),
        ]);
    }

    public function destroy(Category $category)
    {
        if ($category->watchfaces()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Нельзя удалить категорию, пока к ней привязаны циферблаты.',
            ], 422);
        }

        $category->delete();

        return response()->json([
            'success' => true,
        ]);
    }

    public function reorder(Request $request)
    {
        $data = $request->validate([
            'order' => ['required', 'array', 'min:1'],
            'order.*' => ['required', 'integer', 'distinct', 'exists:categories,id'],
        ]);

        DB::transaction(function () use ($data) {
            foreach ($data['order'] as $index => $categoryId) {
                Category::where('id', $categoryId)->update(['sort_order' => $index]);
            }
        });

        return response()->json([
            'success' => true,
            'categories' => Category::orderBy('sort_order')->get()->map(fn (Category $category) => $this->transformCategory($category)),
        ]);
    }

    public function attachWatchface(Request $request, Category $category)
    {
        $data = $request->validate([
            'watchface_id' => ['required', 'integer', 'exists:watchfaces,id'],
        ]);

        $watchface = Watchface::findOrFail($data['watchface_id']);

        $alreadyAttached = DB::table('watchface_category')
            ->where('category_id', $category->id)
            ->where('watchface_id', $watchface->id)
            ->exists();

        if ($alreadyAttached) {
            return response()->json([
                'success' => false,
                'message' => 'Циферблат уже добавлен в эту категорию.',
            ], 422);
        }

        $position = (int) DB::table('watchface_category')
            ->where('category_id', $category->id)
            ->max('position');
        $position = ($position ?? -1) + 1;

        $category->watchfaces()->attach($watchface->id, ['position' => $position]);

        return response()->json([
            'success' => true,
            'category' => $this->transformCategory($category->fresh('watchfaces')),
        ]);
    }

    public function detachWatchface(Category $category, Watchface $watchface)
    {
        $category->watchfaces()->detach($watchface->id);

        return response()->json([
            'success' => true,
            'category' => $this->transformCategory($category->fresh('watchfaces')),
        ]);
    }

    public function reorderWatchfaces(Request $request, Category $category)
    {
        $data = $request->validate([
            'watchface_ids' => ['required', 'array', 'min:1'],
            'watchface_ids.*' => ['required', 'integer', 'distinct'],
        ]);

        $existingIds = $category->watchfaces()->pluck('watchfaces.id')->toArray();
        $ids = array_values(array_intersect($data['watchface_ids'], $existingIds));

        if (empty($ids)) {
            return response()->json([
                'success' => false,
                'message' => 'Нет циферблатов для сортировки.',
            ], 422);
        }

        DB::transaction(function () use ($category, $ids) {
            foreach ($ids as $index => $watchfaceId) {
                DB::table('watchface_category')
                    ->where('category_id', $category->id)
                    ->where('watchface_id', $watchfaceId)
                    ->update(['position' => $index]);
            }
        });

        return response()->json([
            'success' => true,
            'category' => $this->transformCategory($category->fresh('watchfaces')),
        ]);
    }

    private function transformCategory(Category $category): array
    {
        $category->loadMissing(['watchfaces' => function ($query) {
            $query->select('watchfaces.id', 'title', 'slug', 'status', 'price', 'is_free', 'developer_id')
                ->with(['developer:id,brand_name'])
                ->orderBy('watchface_category.position');
        }]);

        return [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'type' => $category->type,
            'sort_order' => $category->sort_order,
            'watchfaces' => $category->watchfaces->map(function (Watchface $watchface) {
                return [
                    'id' => $watchface->id,
                    'title' => $watchface->title,
                    'slug' => $watchface->slug,
                    'status' => $watchface->status,
                    'price' => $watchface->price,
                    'is_free' => (bool) $watchface->is_free,
                    'developer' => $watchface->developer ? [
                        'id' => $watchface->developer->id,
                        'brand_name' => $watchface->developer->brand_name,
                    ] : null,
                ];
            })->values(),
            'watchfaces_count' => $category->watchfaces->count(),
        ];
    }

    private function ensureUniqueSlug(string $slug, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug);
        $candidate = $base ?: Str::random(8);
        $suffix = 1;

        while (
            Category::where('slug', $candidate)
                ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }
}
