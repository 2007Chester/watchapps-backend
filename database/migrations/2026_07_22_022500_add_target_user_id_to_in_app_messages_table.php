<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('in_app_messages', function (Blueprint $table) {
            $table->foreignId('target_user_id')
                ->nullable()
                ->after('audience')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('in_app_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('target_user_id');
        });
    }
};
