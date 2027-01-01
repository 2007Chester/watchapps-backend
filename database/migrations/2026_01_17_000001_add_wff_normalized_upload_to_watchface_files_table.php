<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('watchface_files', function (Blueprint $table) {
            $table->foreignId('normalized_upload_id')
                ->nullable()
                ->after('upload_id')
                ->constrained('uploads')
                ->nullOnDelete();
            $table->foreignId('normalized_from_upload_id')
                ->nullable()
                ->after('normalized_upload_id')
                ->constrained('uploads')
                ->nullOnDelete();
            $table->string('normalized_package', 191)->nullable()->after('normalized_from_upload_id');
        });
    }

    public function down(): void
    {
        Schema::table('watchface_files', function (Blueprint $table) {
            $table->dropConstrainedForeignId('normalized_upload_id');
            $table->dropConstrainedForeignId('normalized_from_upload_id');
            $table->dropColumn('normalized_package');
        });
    }
};
