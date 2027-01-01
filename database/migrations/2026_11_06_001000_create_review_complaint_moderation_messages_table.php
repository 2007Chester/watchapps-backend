<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_complaint_moderation_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('complaint_id')
                ->constrained('watchface_rating_complaints')
                ->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('chat_id', 64)->nullable();
            $table->string('message_id', 191);
            $table->timestamps();

            $table->index(['complaint_id', 'channel'], 'review_complaint_mod_msg_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_complaint_moderation_messages');
    }
};
