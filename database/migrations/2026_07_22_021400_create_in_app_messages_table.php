<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('in_app_messages', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->string('image_url', 2048)->nullable();
            $table->string('cta_label')->nullable();
            $table->string('cta_url', 2048)->nullable();
            $table->string('audience', 16)->default('all'); // all | auth | vip
            $table->boolean('is_active')->default(true);
            $table->timestamp('active_from')->nullable();
            $table->timestamp('active_until')->nullable();
            $table->integer('priority')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'priority']);
            $table->index('audience');
        });

        Schema::create('in_app_message_dismissals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('in_app_message_id')->constrained('in_app_messages')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'in_app_message_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('in_app_message_dismissals');
        Schema::dropIfExists('in_app_messages');
    }
};
