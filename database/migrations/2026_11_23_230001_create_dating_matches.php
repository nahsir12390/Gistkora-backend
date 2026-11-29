<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dating_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lower_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('higher_user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('status', ['active', 'terminated'])->default('active');
            $table->timestamp('matched_at');
            $table->timestamp('unmatched_at')->nullable();
            $table->enum('end_reason', ['unmatched', 'blocked'])->nullable();
            $table->unique(['lower_user_id', 'higher_user_id']);
            $table->index(['lower_user_id', 'status', 'id']);
            $table->index(['higher_user_id', 'status', 'id']);
        });
        DB::statement("ALTER TABLE dating_matches ADD CONSTRAINT dating_matches_valid CHECK (
            lower_user_id < higher_user_id
            AND ((status = 'active' AND unmatched_at IS NULL AND end_reason IS NULL)
                OR (status = 'terminated' AND unmatched_at IS NOT NULL AND end_reason IS NOT NULL))
        )");
    }

    public function down(): void
    {
        Schema::dropIfExists('dating_matches');
    }
};
