<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // SQLite не поддерживает MODIFY COLUMN / ENUM — в тестах тип хранится как строка.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // Изменяем enum для добавления 'game'
        DB::statement("ALTER TABLE watchfaces MODIFY COLUMN type ENUM('watchface', 'app', 'game') DEFAULT 'watchface'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        // Возвращаем обратно к двум типам (удаляем записи с типом 'game' перед этим)
        DB::statement("ALTER TABLE watchfaces MODIFY COLUMN type ENUM('watchface', 'app') DEFAULT 'watchface'");
    }
};
