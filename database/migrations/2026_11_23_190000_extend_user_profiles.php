<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->string('username', 24)->nullable()->collation('utf8mb4_unicode_ci')->unique();
            $table->string('biography', 500)->nullable();
            $table->string('visibility', 12)->default('private');
            $table->boolean('show_interests')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn(['username', 'biography', 'visibility', 'show_interests']);
        });
    }
};
