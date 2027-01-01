<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_transition_events', function (Blueprint $table) {
            $table->id();
            /** click | open */
            $table->string('event', 16);
            /** banner | category | watchface | catalog_section | showcase | developer */
            $table->string('target_type', 32);
            $table->unsignedBigInteger('target_id')->nullable();
            /** slug или ключ раздела: top, new, discounts, free, developers, showcases */
            $table->string('target_key', 64)->nullable();
            /** home | banner | category | catalog_section | search | showcase | notification | other */
            $table->string('source_type', 32)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_key', 64)->nullable();
            /** web | android */
            $table->string('platform', 16)->default('web');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamps();

            $table->index(['target_type', 'target_id', 'event', 'created_at'], 'cte_target_event_created');
            $table->index(['target_type', 'target_key', 'event', 'created_at'], 'cte_target_key_event_created');
            $table->index(['source_type', 'source_id', 'event', 'created_at'], 'cte_source_event_created');
            $table->index(['created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_transition_events');
    }
};
