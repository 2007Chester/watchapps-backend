<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('registration_bonus_eligible')
                ->default(false)
                ->after('email_verified_at');
            $table->timestamp('registration_bonus_awarded_at')
                ->nullable()
                ->after('registration_bonus_eligible');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['registration_bonus_eligible', 'registration_bonus_awarded_at']);
        });
    }
};
