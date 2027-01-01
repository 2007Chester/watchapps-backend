<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('watchfaces', function (Blueprint $table) {
            if (! Schema::hasColumn('watchfaces', 'discount_price')) {
                $table->integer('discount_price')->nullable()->after('price');
            }
            if (! Schema::hasColumn('watchfaces', 'discount_end_at')) {
                $table->dateTime('discount_end_at')->nullable()->after('discount_price');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('watchfaces', function (Blueprint $table) {
            $columns = array_values(array_filter([
                Schema::hasColumn('watchfaces', 'discount_end_at') ? 'discount_end_at' : null,
                Schema::hasColumn('watchfaces', 'discount_price') ? 'discount_price' : null,
            ]));
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
