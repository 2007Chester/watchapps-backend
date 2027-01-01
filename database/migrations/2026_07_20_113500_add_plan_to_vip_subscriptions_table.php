<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vip_subscriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('vip_subscriptions', 'plan')) {
                $table->string('plan', 16)->default('month')->after('provider');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vip_subscriptions', function (Blueprint $table) {
            if (Schema::hasColumn('vip_subscriptions', 'plan')) {
                $table->dropColumn('plan');
            }
        });
    }
};
