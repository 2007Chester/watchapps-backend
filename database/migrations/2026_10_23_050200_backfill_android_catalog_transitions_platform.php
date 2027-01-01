<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Старые Android-клиенты не слали platform (kotlinx encodeDefaults=false),
 * события писались как web. Переносим okhttp/Dalvik → android.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('catalog_transition_events')
            ->where('platform', 'web')
            ->where(function ($q) {
                $q->where('user_agent', 'like', '%okhttp%')
                    ->orWhere('user_agent', 'like', '%OkHttp%')
                    ->orWhere('user_agent', 'like', '%Dalvik%');
            })
            ->update(['platform' => 'android']);
    }

    public function down(): void
    {
        // Не откатываем: нельзя отличить исправленные от изначально android.
    }
};
