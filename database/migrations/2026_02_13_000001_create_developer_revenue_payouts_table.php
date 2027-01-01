<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('developer_revenue_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('developer_id')->constrained('users')->cascadeOnDelete();
            $table->string('month_key', 7);
            $table->timestamp('paid_at');
            $table->foreignId('paid_by_admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['developer_id', 'month_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_revenue_payouts');
    }
};
