<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dating_profiles', function (Blueprint $table) {
            $table->boolean('use_main_display_name')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('dating_profiles', function (Blueprint $table) {
            $table->dropColumn('use_main_display_name');
        });
    }
};
