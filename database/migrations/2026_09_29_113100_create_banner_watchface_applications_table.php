<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banner_watchface_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('banner_id')->constrained('banners')->cascadeOnDelete();
            $table->foreignId('watchface_id')->constrained('watchfaces')->cascadeOnDelete();
            $table->foreignId('developer_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->text('message')->nullable();
            $table->text('admin_comment')->nullable();
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('moderated_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['developer_id', 'status']);
            $table->index(['banner_id', 'status']);
            $table->index(['banner_id', 'watchface_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banner_watchface_applications');
    }
};
