<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lower_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('higher_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('requester_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 12)->default('pending');
            $table->unique(['lower_user_id', 'higher_user_id']);
            $table->index(['lower_user_id', 'status', 'id']);
            $table->index(['higher_user_id', 'status', 'id']);
            $table->timestamps();
        });
        DB::statement("ALTER TABLE connections ADD CONSTRAINT connections_valid_pair CHECK (
            lower_user_id < higher_user_id
            AND requester_id IN (lower_user_id, higher_user_id)
            AND status IN ('pending', 'accepted')
        )");
    }

    public function down(): void
    {
        Schema::dropIfExists('connections');
    }
};
