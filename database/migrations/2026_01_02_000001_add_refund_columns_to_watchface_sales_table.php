<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->foreignId('developer_id')
                ->nullable()
                ->after('user_id')
                ->constrained('users')
                ->nullOnDelete();
            $table->decimal('developer_revenue', 10, 2)->default(0)->after('price');
            $table->decimal('platform_revenue', 10, 2)->default(0)->after('developer_revenue');
            $table->decimal('platform_fee_percent', 5, 4)->nullable()->after('platform_revenue');
            $table->timestamp('confirmed_at')->nullable()->after('order_id');
            $table->timestamp('refunded_at')->nullable()->after('confirmed_at');
            $table->string('refund_reason')->nullable()->after('refunded_at');
        });
    }

    public function down(): void
    {
        Schema::table('watchface_sales', function (Blueprint $table) {
            $table->dropForeign(['developer_id']);
            $table->dropColumn([
                'developer_id',
                'developer_revenue',
                'platform_revenue',
                'platform_fee_percent',
                'confirmed_at',
                'refunded_at',
                'refund_reason',
            ]);
        });
    }
};
