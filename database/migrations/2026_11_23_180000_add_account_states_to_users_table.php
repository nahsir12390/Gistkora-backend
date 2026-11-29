<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
            $table->string('account_status', 24)->default('active');
            $table->string('onboarding_status', 24)->default('pending');
            $table->string('adult_eligibility_status', 24)->default('pending');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['account_status', 'onboarding_status', 'adult_eligibility_status']);
        });
    }
};
