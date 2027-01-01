<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE watchface_files MODIFY COLUMN type ENUM('icon','banner','screenshot','watch_screenshot','aod_screenshot','apk','wff','preview_video','push_notification') NOT NULL");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE watchface_files MODIFY COLUMN type ENUM('icon','banner','screenshot','watch_screenshot','apk','wff','preview_video','push_notification') NOT NULL");
    }
};
