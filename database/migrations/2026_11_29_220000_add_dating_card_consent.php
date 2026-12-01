<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dating_profiles', function (Blueprint $table) {
            $table->boolean('share_biography')->default(false);
            $table->string('dating_display_name', 50)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dating_profiles', function (Blueprint $table) {
            $table->dropColumn(['share_biography', 'dating_display_name']);
        });
    }
};
