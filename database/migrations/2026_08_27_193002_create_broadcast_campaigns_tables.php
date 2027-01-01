<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcast_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('type', 64)->default('editor_choice')->index();
            $table->foreignId('watchface_id')->constrained('watchfaces')->cascadeOnDelete();
            $table->string('title');
            $table->string('status', 32)->default('pending')->index();
            $table->foreignId('created_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('image_url', 2048)->nullable();
            $table->json('stats')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('broadcast_campaign_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('broadcast_campaign_id')->constrained('broadcast_campaigns')->cascadeOnDelete();
            $table->string('event', 32);
            $table->string('channel', 32)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_key', 80);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(
                ['broadcast_campaign_id', 'event', 'actor_key'],
                'broadcast_campaign_events_unique'
            );
            $table->index(['broadcast_campaign_id', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_campaign_events');
        Schema::dropIfExists('broadcast_campaigns');
    }
};
