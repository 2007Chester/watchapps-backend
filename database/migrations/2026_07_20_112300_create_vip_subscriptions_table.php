<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'vip_expires_at')) {
                $table->timestamp('vip_expires_at')->nullable()->after('is_vip');
            }
        });

        Schema::create('vip_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 32)->default('pending'); // pending|active|cancelled|expired|past_due
            $table->string('provider', 32)->default('tinkoff');
            $table->string('customer_key', 64)->nullable();
            $table->string('rebill_id', 64)->nullable();
            $table->string('parent_order_id', 128)->nullable();
            $table->string('parent_payment_id', 64)->nullable();
            $table->unsignedInteger('amount_kopecks')->default(15000);
            $table->string('currency', 8)->default('RUB');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('last_charge_at')->nullable();
            $table->string('last_charge_order_id', 128)->nullable();
            $table->timestamps();

            $table->index(['status', 'current_period_end']);
            $table->index('parent_order_id');
            $table->index('last_charge_order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vip_subscriptions');
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'vip_expires_at')) {
                $table->dropColumn('vip_expires_at');
            }
        });
    }
};
