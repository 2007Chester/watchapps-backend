<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->foreignId('developer_id')
                ->nullable()
                ->after('username')
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('developer_confirmed_at')->nullable()->after('developer_id');
            $table->boolean('sales_reports_enabled')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->dropForeign(['developer_id']);
            $table->dropColumn(['developer_id', 'developer_confirmed_at', 'sales_reports_enabled']);
        });
    }
};
