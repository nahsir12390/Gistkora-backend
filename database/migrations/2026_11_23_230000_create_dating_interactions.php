<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dating_interactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('users')->cascadeOnDelete();
            $table->enum('type', ['like', 'pass']);
            $table->timestamp('suppressed_until')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 24)->nullable();
            $slot = $table->unsignedTinyInteger('active_slot')->nullable();
            if (DB::connection()->getDriverName() === 'pgsql') {
                $slot->storedAs('CASE WHEN ended_at IS NULL THEN 1 ELSE NULL END');
            } else {
                $slot->virtualAs('CASE WHEN ended_at IS NULL THEN 1 ELSE NULL END');
            }
            $table->timestamps();
            $table->unique(['actor_id', 'target_id', 'active_slot'], 'dating_interactions_active_edge');
            $table->index(['actor_id', 'active_slot', 'type', 'target_id'], 'dating_interactions_owner_list');
        });
        DB::statement("ALTER TABLE dating_interactions ADD CONSTRAINT dating_interactions_valid CHECK (
            actor_id <> target_id
            AND ((type = 'pass' AND suppressed_until IS NOT NULL) OR (type = 'like' AND suppressed_until IS NULL))
            AND ((ended_at IS NULL AND end_reason IS NULL) OR (ended_at IS NOT NULL AND end_reason IS NOT NULL))
        )");
    }

    public function down(): void
    {
        Schema::dropIfExists('dating_interactions');
    }
};
