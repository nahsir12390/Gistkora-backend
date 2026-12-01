<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $username = $table->string('username', 24)->nullable()->unique();
            if (DB::connection()->getDriverName() !== 'pgsql') {
                $username->collation('utf8mb4_unicode_ci');
            }
            $table->string('biography', 500)->nullable();
            $table->string('visibility', 12)->default('private');
            $table->boolean('show_interests')->default(false);
        });
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX user_profiles_normalized_username_unique ON user_profiles (LOWER(username))');
        }
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn(['username', 'biography', 'visibility', 'show_interests']);
        });
    }
};
