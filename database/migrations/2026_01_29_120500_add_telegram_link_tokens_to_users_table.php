<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('telegram_link_token_hash', 64)->nullable()->after('telegram_username');
            $table->dateTime('telegram_link_token_expires_at')->nullable()->after('telegram_link_token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['telegram_link_token_hash', 'telegram_link_token_expires_at']);
        });
    }
};
