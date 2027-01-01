<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('watchface_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('watchface_id')->constrained('watchfaces')->cascadeOnDelete();
            $table->string('locale', 8);
            $table->string('title');
            $table->longText('description')->nullable();
            $table->timestamps();

            $table->unique(['watchface_id', 'locale']);
            $table->index('locale');
        });

        Schema::create('watchface_countries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('watchface_id')->constrained('watchfaces')->cascadeOnDelete();
            $table->string('country_code', 2);
            $table->timestamps();

            $table->unique(['watchface_id', 'country_code']);
            $table->index('country_code');
        });

        Schema::table('watchface_files', function (Blueprint $table) {
            $table->string('locale', 8)->nullable()->after('type');
            $table->index(['type', 'locale']);
        });

        $now = now();
        DB::table('watchfaces')->orderBy('id')->chunkById(200, function ($rows) use ($now) {
            $inserts = [];
            foreach ($rows as $row) {
                $inserts[] = [
                    'watchface_id' => $row->id,
                    'locale' => 'ru',
                    'title' => $row->title,
                    'description' => $row->description,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($inserts !== []) {
                DB::table('watchface_translations')->insert($inserts);
            }
        });
    }

    public function down(): void
    {
        Schema::table('watchface_files', function (Blueprint $table) {
            $table->dropIndex(['type', 'locale']);
            $table->dropColumn('locale');
        });
        Schema::dropIfExists('watchface_countries');
        Schema::dropIfExists('watchface_translations');
    }
};
