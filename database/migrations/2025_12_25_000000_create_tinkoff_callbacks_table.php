<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tinkoff_callbacks', function (Blueprint $table) {
            $table->id();
            $table->string('order_id')->nullable();
            $table->string('payment_id')->nullable();
            $table->string('status')->nullable();
            $table->boolean('success')->default(false);
            $table->string('error_code')->nullable();
            $table->text('message')->nullable();
            $table->unsignedBigInteger('amount')->nullable();
            $table->string('token')->nullable();
            $table->boolean('token_valid')->default(false);
            $table->json('payload')->nullable();
            $table->json('headers')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tinkoff_callbacks');
    }
};


