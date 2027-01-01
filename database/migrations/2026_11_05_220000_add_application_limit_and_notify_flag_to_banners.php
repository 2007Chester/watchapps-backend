<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->unsignedSmallInteger('applications_per_developer')->nullable()->after('applications_until');
            $table->boolean('notify_developers_on_applications')->default(false)->after('applications_per_developer');
        });
    }

    public function down(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->dropColumn(['applications_per_developer', 'notify_developers_on_applications']);
        });
    }
};
