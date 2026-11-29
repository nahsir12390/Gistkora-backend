<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->boolean('is_discoverable')->default(false);
            $table->boolean('allow_follows')->default(true);
            $table->boolean('allow_connection_requests')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', fn (Blueprint $table) => $table->dropColumn([
            'is_discoverable', 'allow_follows', 'allow_connection_requests',
        ]));
    }
};
