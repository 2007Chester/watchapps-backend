<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watchface_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('watchface_id')->constrained('watchfaces')->cascadeOnDelete();
            $table->string('country_code', 2);
            $table->string('currency', 3);
            $table->decimal('price', 12, 2);
            $table->timestamps();

            $table->unique(['watchface_id', 'country_code']);
            $table->index('country_code');
            $table->index('currency');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('watchface_prices');
    }
};
