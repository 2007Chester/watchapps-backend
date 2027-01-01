<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('in_app_message_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('in_app_message_id')->constrained('in_app_messages')->cascadeOnDelete();
            /** delivered | viewed | cta | closed */
            $table->string('event', 16);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            /** u:{id} | c:{client_uuid} — для уникальности по устройству/пользователю */
            $table->string('actor_key', 80);
            $table->timestamps();

            $table->unique(['in_app_message_id', 'event', 'actor_key'], 'iam_events_unique');
            $table->index(['in_app_message_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('in_app_message_events');
    }
};
