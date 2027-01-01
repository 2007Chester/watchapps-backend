<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('constructor_assets', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32); // background|indices|icon|hand|font
            $table->string('subtype', 64)->nullable();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('file_url', 2048);
            $table->string('preview_url', 2048)->nullable();
            $table->foreignId('upload_id')->nullable()->constrained('uploads')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('constructor_assets');
    }
};
