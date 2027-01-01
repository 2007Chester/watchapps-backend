<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->boolean('notify_telegram_on_activate')->default(true)->after('notify_email_on_activate');
            $table->boolean('notify_max_on_activate')->default(true)->after('notify_telegram_on_activate');
        });
    }

    public function down(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->dropColumn(['notify_telegram_on_activate', 'notify_max_on_activate']);
        });
    }
};
