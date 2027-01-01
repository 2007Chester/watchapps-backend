<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('user_devices')) {
            return;
        }

        Schema::table('user_devices', function (Blueprint $table) {
            if (!Schema::hasColumn('user_devices', 'device_model')) {
                $table->string('device_model')->nullable()->after('device_type');
            }
            if (!Schema::hasColumn('user_devices', 'device_os_version')) {
                $table->string('device_os_version', 50)->nullable()->after('device_model');
            }
            if (!Schema::hasColumn('user_devices', 'device_sdk')) {
                $table->unsignedInteger('device_sdk')->nullable()->after('device_os_version');
            }
            if (!Schema::hasColumn('user_devices', 'first_seen_at')) {
                $table->timestamp('first_seen_at')->nullable()->after('device_sdk');
            }
            if (!Schema::hasColumn('user_devices', 'last_seen_at')) {
                $table->timestamp('last_seen_at')->nullable()->after('first_seen_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('user_devices')) {
            return;
        }

        Schema::table('user_devices', function (Blueprint $table) {
            if (Schema::hasColumn('user_devices', 'device_os_version')) {
                $table->dropColumn('device_os_version');
            }
            if (Schema::hasColumn('user_devices', 'device_sdk')) {
                $table->dropColumn('device_sdk');
            }
            if (Schema::hasColumn('user_devices', 'last_seen_at')) {
                $table->dropColumn('last_seen_at');
            }
            if (Schema::hasColumn('user_devices', 'first_seen_at')) {
                $table->dropColumn('first_seen_at');
            }
            if (Schema::hasColumn('user_devices', 'device_model')) {
                $table->dropColumn('device_model');
            }
        });
    }
};
