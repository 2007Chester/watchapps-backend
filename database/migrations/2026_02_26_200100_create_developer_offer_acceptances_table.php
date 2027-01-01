<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('developer_offer_acceptances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('developer_offer_document_id')->constrained('developer_offer_documents')->cascadeOnDelete();
            $table->timestamp('accepted_at');
            $table->string('accepted_ip', 45)->nullable();
            $table->text('accepted_user_agent')->nullable();

            $table->unique(['user_id', 'developer_offer_document_id'], 'developer_offer_acceptances_user_document_unique');
            $table->index(['developer_offer_document_id', 'accepted_at'], 'developer_offer_acceptances_document_time_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_offer_acceptances');
    }
};
