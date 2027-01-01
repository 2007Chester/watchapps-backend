<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('tc001_last_used_at')->nullable();
            $table->string('tc001_last_used_ip', 64)->nullable();
            $table->string('tc001_last_used_user_agent', 512)->nullable();

            $table->string('awtrix_host', 255)->nullable();
            $table->string('awtrix_app_id', 128)->nullable();
            $table->boolean('awtrix_enabled')->default(false);
            $table->string('awtrix_username', 128)->nullable();
            $table->string('awtrix_password', 255)->nullable();
            $table->timestamp('awtrix_last_pushed_at')->nullable();
            $table->unsignedSmallInteger('awtrix_last_status_code')->nullable();
            $table->string('awtrix_last_error', 512)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'tc001_last_used_at',
                'tc001_last_used_ip',
                'tc001_last_used_user_agent',
                'awtrix_host',
                'awtrix_app_id',
                'awtrix_enabled',
                'awtrix_username',
                'awtrix_password',
                'awtrix_last_pushed_at',
                'awtrix_last_status_code',
                'awtrix_last_error',
            ]);
        });
    }
};
