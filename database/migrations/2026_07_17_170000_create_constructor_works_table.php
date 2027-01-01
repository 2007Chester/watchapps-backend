<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('constructor_works', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('name');
            $table->json('design');
            $table->string('preview_url')->nullable();
            $table->foreignId('compiled_upload_id')->nullable()->constrained('uploads')->nullOnDelete();
            $table->foreignId('watchface_id')->nullable()->constrained('watchfaces')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('constructor_works');
    }
};
