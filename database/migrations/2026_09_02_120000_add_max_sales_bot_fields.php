<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('max_username', 64)->nullable()->after('telegram_link_token_expires_at');
            $table->string('max_link_token_hash', 64)->nullable()->after('max_username');
            $table->timestamp('max_link_token_expires_at')->nullable()->after('max_link_token_hash');
        });

        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->timestamp('developer_max_notified_at')->nullable()->after('developer_notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->dropColumn('developer_max_notified_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'max_username',
                'max_link_token_hash',
                'max_link_token_expires_at',
            ]);
        });
    }
};
