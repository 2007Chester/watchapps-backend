<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watchface_file_normalizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('watchface_file_id')
                ->constrained('watchface_files')
                ->cascadeOnDelete();
            $table->string('client_package', 191);
            $table->foreignId('normalized_upload_id')
                ->nullable()
                ->constrained('uploads')
                ->nullOnDelete();
            $table->foreignId('normalized_from_upload_id')
                ->nullable()
                ->constrained('uploads')
                ->nullOnDelete();
            $table->string('normalized_package', 191)->nullable();
            $table->string('validation_status', 32)->nullable();
            $table->text('validation_token')->nullable();
            $table->json('validation_errors')->nullable();
            $table->json('validation_warnings')->nullable();
            $table->longText('validation_report')->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->string('validator_version', 50)->nullable();
            $table->timestamps();

            $table->unique(['watchface_file_id', 'client_package'], 'wff_norm_client_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watchface_file_normalizations');
    }
};
