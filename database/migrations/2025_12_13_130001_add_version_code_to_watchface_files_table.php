<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_files', function (Blueprint $table) {
            if (! Schema::hasColumn('watchface_files', 'version_code')) {
                $table->integer('version_code')->nullable()->after('version');
            }
        });
    }

    public function down(): void
    {
        Schema::table('watchface_files', function (Blueprint $table) {
            if (Schema::hasColumn('watchface_files', 'version_code')) {
                $table->dropColumn('version_code');
            }
        });
    }
};
