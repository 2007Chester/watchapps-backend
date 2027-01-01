<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watchface_rating_complaints', function (Blueprint $table) {
            $table->id();

            $table->foreignId('rating_id')
                ->nullable()
                ->constrained('watchface_ratings')
                ->nullOnDelete();

            $table->foreignId('watchface_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('developer_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->text('reason');

            $table->unsignedTinyInteger('review_rating');
            $table->text('review_comment')->nullable();
            $table->string('review_user_name')->nullable();

            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');

            $table->foreignId('admin_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('admin_comment')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->timestamps();

            $table->unique(['rating_id', 'developer_id']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watchface_rating_complaints');
    }
};
