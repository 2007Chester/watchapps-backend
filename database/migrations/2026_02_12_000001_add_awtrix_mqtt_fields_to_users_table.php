<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('awtrix_mqtt_username', 128)->nullable();
            $table->string('awtrix_mqtt_password', 255)->nullable();
            $table->string('awtrix_mqtt_prefix', 64)->nullable();
            $table->boolean('awtrix_mqtt_enabled')->default(false);
            $table->timestamp('awtrix_mqtt_last_pushed_at')->nullable();
            $table->string('awtrix_mqtt_last_error', 512)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'awtrix_mqtt_username',
                'awtrix_mqtt_password',
                'awtrix_mqtt_prefix',
                'awtrix_mqtt_enabled',
                'awtrix_mqtt_last_pushed_at',
                'awtrix_mqtt_last_error',
            ]);
        });
    }
};
