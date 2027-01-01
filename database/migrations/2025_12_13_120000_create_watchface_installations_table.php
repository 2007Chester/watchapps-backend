<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('watchface_installations', function (Blueprint $table) {
            $table->id();
            $table->string('install_id')->unique();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            $table->foreignId('watchface_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            $table->foreignId('watchface_file_id')
                ->nullable()
                ->constrained('watchface_files')
                ->nullOnDelete();

            $table->string('status', 30);
            $table->string('error')->nullable();
            $table->unsignedInteger('device_sdk')->nullable();
            $table->string('wear_os_version', 50)->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('watchface_installations');
    }
};




