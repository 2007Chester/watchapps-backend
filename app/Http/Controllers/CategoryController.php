<?php

namespace App\Http\Controllers;

use App\Models\Category;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    /**
     * Получить список категорий для указанного типа
     */
    public function index(Request $request)
    {
        $type = $request->input('type', 'watchface'); // По умолчанию watchface
        
        // Валидация типа
        if (!in_array($type, ['watchface', 'app', 'game'])) {
            $type = 'watchface';
        }
        
        if ($type === 'app') {
            $categories = collect([
                Category::firstOrCreate(
                    ['slug' => 'prilozheniya', 'type' => 'app'],
                    ['name' => 'Приложения', 'sort_order' => 1]
                )
            ]);
        } elseif ($type === 'game') {
            $categories = collect([
                Category::firstOrCreate(
                    ['slug' => 'igry', 'type' => 'game'],
                    ['name' => 'Игры', 'sort_order' => 1]
                )
            ]);
        } else {
            $categories = Category::where('type', $type)
                ->orderBy('sort_order', 'asc')
                ->get();
        }

        return response()->json([
            'success' => true,
            'categories' => $categories
        ]);
    }
}










