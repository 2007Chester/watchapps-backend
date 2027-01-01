<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dateTime('developer_banned_at')->nullable()->after('developer_verified_by_admin');
            $table->text('developer_ban_reason')->nullable()->after('developer_banned_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['developer_banned_at', 'developer_ban_reason']);
        });
    }
};
