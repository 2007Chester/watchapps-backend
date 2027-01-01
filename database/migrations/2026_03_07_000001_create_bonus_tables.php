<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_bonus_balance', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->unique()
                ->constrained()
                ->cascadeOnDelete();
            $table->bigInteger('available_balance')->default(0);
            $table->unsignedBigInteger('total_credited')->default(0);
            $table->unsignedBigInteger('total_debited')->default(0);
            $table->timestamps();

        });

        Schema::create('bonus_ledger', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->enum('operation_type', [
                'accrual',
                'spend',
                'refund_return_spend',
                'refund_reverse_accrual',
                'expire',
                'manual_adjustment',
            ]);
            $table->enum('direction', ['credit', 'debit']);
            $table->unsignedBigInteger('amount');
            $table->bigInteger('balance_before');
            $table->bigInteger('balance_after');
            $table->string('idempotency_key')->unique();
            $table->string('order_id')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('order_id');
        });

        Schema::create('bonus_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->foreignId('accrual_ledger_id')
                ->nullable()
                ->constrained('bonus_ledger')
                ->nullOnDelete();
            $table->unsignedBigInteger('amount_total');
            $table->unsignedBigInteger('amount_spent')->default(0);
            $table->unsignedBigInteger('amount_remaining');
            $table->enum('status', ['active', 'spent', 'expired'])->default('active');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at']);
            $table->unique('accrual_ledger_id');
        });

        Schema::create('bonus_batch_spends', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')
                ->constrained('bonus_batches')
                ->cascadeOnDelete();
            $table->foreignId('spend_ledger_id')
                ->constrained('bonus_ledger')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->timestamps();

            $table->unique(['batch_id', 'spend_ledger_id']);
            $table->index('spend_ledger_id');
        });

        Schema::create('bonus_program_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_enabled')->default(true);
            $table->decimal('accrual_percent', 5, 2)->default(0);
            $table->decimal('max_redeem_percent', 5, 2)->default(0);
            $table->unsignedInteger('points_lifetime_days')->default(365);
            $table->foreignId('updated_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

        });

        Schema::create('bonus_program_settings_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bonus_program_settings_id')
                ->constrained('bonus_program_settings')
                ->cascadeOnDelete();
            $table->foreignId('changed_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->json('old_values')->nullable();
            $table->json('new_values');
            $table->timestamps();

            $table->index(['bonus_program_settings_id', 'created_at'], 'bonus_settings_history_settings_created_idx');
            $table->index(['changed_by_user_id', 'created_at'], 'bonus_settings_history_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bonus_program_settings_history');
        Schema::dropIfExists('bonus_program_settings');
        Schema::dropIfExists('bonus_batch_spends');
        Schema::dropIfExists('bonus_batches');
        Schema::dropIfExists('bonus_ledger');
        Schema::dropIfExists('user_bonus_balance');
    }
};
