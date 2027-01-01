<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('showcase_moderation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('showcase_id')->constrained('showcases')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('chat_id', 64)->nullable();
            $table->string('message_id', 191);
            $table->timestamps();

            $table->index(['showcase_id', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('showcase_moderation_messages');
    }
};
