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
        Schema::create('max_chats', function (Blueprint $table) {
            $table->id();
            $table->string('chat_id'); // ID чата или канала в MAX
            $table->string('bot_type')->default('broadcast'); // Тип бота: broadcast, sales
            $table->string('type')->default('channel'); // channel, group, private
            $table->string('title')->nullable();
            $table->string('username')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('developer_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamp('developer_confirmed_at')->nullable();
            $table->boolean('sales_reports_enabled')->default(false);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['bot_type', 'chat_id'], 'max_chats_bot_type_chat_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('max_chats');
    }
};
