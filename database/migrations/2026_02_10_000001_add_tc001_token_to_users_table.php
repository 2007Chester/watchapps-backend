<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('tc001_token_hash', 64)->nullable()->unique();
            $table->timestamp('tc001_token_created_at')->nullable();
            $table->timestamp('tc001_token_revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'tc001_token_hash',
                'tc001_token_created_at',
                'tc001_token_revoked_at',
            ]);
        });
    }
};
