<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('watchface_files', function (Blueprint $table) {
            $table->string('validation_status')->nullable()->after('wear_os_version');
            $table->text('validation_token')->nullable()->after('validation_status');
            $table->json('validation_errors')->nullable()->after('validation_token');
            $table->json('validation_warnings')->nullable()->after('validation_errors');
            $table->json('validation_report')->nullable()->after('validation_warnings');
            $table->timestamp('validated_at')->nullable()->after('validation_report');
            $table->string('validator_version')->nullable()->after('validated_at');
        });
    }

    public function down(): void
    {
        Schema::table('watchface_files', function (Blueprint $table) {
            $table->dropColumn([
                'validation_status',
                'validation_token',
                'validation_errors',
                'validation_warnings',
                'validation_report',
                'validated_at',
                'validator_version',
            ]);
        });
    }
};
