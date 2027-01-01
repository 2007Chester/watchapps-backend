<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            // Refuse a blocking table copy on the live payment log.
            DB::statement('ALTER TABLE tinkoff_callbacks ADD INDEX tinkoff_callbacks_order_id_index (order_id), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table('tinkoff_callbacks', function (Blueprint $table) {
            $table->index('order_id');
        });
    }

    public function down(): void
    {
        Schema::table('tinkoff_callbacks', function (Blueprint $table) {
            $table->dropIndex(['order_id']);
        });
    }
};
