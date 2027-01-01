<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('showcase_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('showcase_id')->constrained('showcases')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'showcase_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('showcase_likes');
    }
};
