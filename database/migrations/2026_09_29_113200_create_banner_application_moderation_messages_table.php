<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banner_application_moderation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')
                ->constrained('banner_watchface_applications')
                ->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('chat_id', 64)->nullable();
            $table->string('message_id', 191);
            $table->timestamps();

            $table->index(['application_id', 'channel'], 'banner_app_mod_msg_app_channel');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banner_application_moderation_messages');
    }
};
