<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_blocks', function (Blueprint $table) {
            $table->foreignId('blocker_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['blocker_id', 'blocked_id']);
            $table->index(['blocked_id', 'blocker_id']);
            $table->timestamp('created_at');
        });
        DB::statement('ALTER TABLE user_blocks ADD CONSTRAINT user_blocks_distinct_users CHECK (blocker_id <> blocked_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_blocks');
    }
};
