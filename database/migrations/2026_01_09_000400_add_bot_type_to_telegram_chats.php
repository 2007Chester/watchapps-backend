<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->string('bot_type')->default('sales')->after('chat_id');
        });

        DB::table('telegram_chats')->update(['bot_type' => 'sales']);

        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->dropUnique('telegram_chats_chat_id_unique');
            $table->unique(['bot_type', 'chat_id'], 'telegram_chats_bot_type_chat_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->dropUnique('telegram_chats_bot_type_chat_id_unique');
        });

        Schema::table('telegram_chats', function (Blueprint $table) {
            $table->dropColumn('bot_type');
            $table->unique('chat_id');
        });
    }
};
