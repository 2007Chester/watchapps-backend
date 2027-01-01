<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Category;

class CategorySeeder extends Seeder
{
    public function run(): void
    {
        // Категории для циферблатов (оставляем существующие)
        $watchfaceCategories = [
            ['name' => 'Аналоговые',   'slug' => 'analogovye',    'sort_order' => 1, 'type' => 'watchface'],
            ['name' => 'Цифровые',     'slug' => 'cifrovye',      'sort_order' => 2, 'type' => 'watchface'],
            ['name' => 'Гибридные',    'slug' => 'gibridnye',     'sort_order' => 3, 'type' => 'watchface'],
            ['name' => 'Анимационные', 'slug' => 'animacionnye',  'sort_order' => 4, 'type' => 'watchface'],
            ['name' => 'Минимализм',   'slug' => 'minimalizm',    'sort_order' => 5, 'type' => 'watchface'],
            ['name' => 'Классические', 'slug' => 'klassicheskie', 'sort_order' => 6, 'type' => 'watchface'],
            ['name' => 'Спортивные',   'slug' => 'sportivnye',    'sort_order' => 7, 'type' => 'watchface'],
            ['name' => 'Женские',      'slug' => 'zhenskie',      'sort_order' => 8, 'type' => 'watchface'],
        ];

        // Категория для приложений (единая)
        $appCategories = [
            ['name' => 'Приложения', 'slug' => 'prilozheniya', 'sort_order' => 1, 'type' => 'app'],
        ];

        // Категория для игр (единая)
        $gameCategories = [
            ['name' => 'Игры', 'slug' => 'igry', 'sort_order' => 1, 'type' => 'game'],
        ];

        // Объединяем все категории
        $allCategories = array_merge($watchfaceCategories, $appCategories, $gameCategories);

        foreach ($allCategories as $category) {
            Category::updateOrCreate(
                ['slug' => $category['slug'], 'type' => $category['type']],
                $category
            );
        }
        
        // Удаляем старые категории для циферблатов, которых нет в новом списке
        $watchfaceSlugs = array_column($watchfaceCategories, 'slug');
        Category::where('type', 'watchface')
            ->whereNotIn('slug', $watchfaceSlugs)
            ->delete();
    }
}
