<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('link_codes')) {
            return;
        }

        // SQLite: пересоздаём таблицу с nullable user_id (нет MODIFY / SET FOREIGN_KEY_CHECKS).
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('link_codes', function (Blueprint $table) {
                $table->dropForeign(['user_id']);
            });

            Schema::table('link_codes', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->change();
            });

            Schema::table('link_codes', function (Blueprint $table) {
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            });

            return;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        DB::statement('ALTER TABLE `link_codes` DROP FOREIGN KEY IF EXISTS `link_codes_user_id_foreign`;');
        DB::statement('ALTER TABLE `link_codes` MODIFY `user_id` BIGINT UNSIGNED NULL;');
        DB::statement('ALTER TABLE `link_codes` ADD CONSTRAINT `link_codes_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;');
        DB::statement('SET FOREIGN_KEY_CHECKS=1;');
    }

    public function down(): void
    {
        Schema::table('link_codes', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreignId('user_id')->nullable(false)->change()->constrained()->onDelete('cascade');
        });
    }
};
