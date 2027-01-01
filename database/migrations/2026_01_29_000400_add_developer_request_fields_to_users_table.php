<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('portfolio_url', 500)->nullable()->after('brand_name');
            $table->string('developer_request_status', 32)->default('draft')->after('developer_verified_by_admin');
            $table->dateTime('developer_request_submitted_at')->nullable()->after('developer_request_status');
            $table->dateTime('developer_request_rejected_at')->nullable()->after('developer_request_submitted_at');
            $table->dateTime('developer_request_next_available_at')->nullable()->after('developer_request_rejected_at');
        });

        DB::table('users')
            ->where('developer_verified_by_admin', true)
            ->update(['developer_request_status' => 'approved']);

        DB::table('users')
            ->where('developer_verified_by_admin', false)
            ->where('onboarding_completed', true)
            ->update([
                'developer_request_status' => 'pending',
                'developer_request_submitted_at' => DB::raw('COALESCE(developer_request_submitted_at, updated_at)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'portfolio_url',
                'developer_request_status',
                'developer_request_submitted_at',
                'developer_request_rejected_at',
                'developer_request_next_available_at',
            ]);
        });
    }
};
