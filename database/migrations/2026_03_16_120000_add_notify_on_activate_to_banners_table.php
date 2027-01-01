<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->boolean('notify_push_on_activate')->default(true)->after('sort_order');
            $table->boolean('notify_email_on_activate')->default(true)->after('notify_push_on_activate');
        });
    }

    public function down(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->dropColumn(['notify_push_on_activate', 'notify_email_on_activate']);
        });
    }
};
