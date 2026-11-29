<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dating_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dating_profile_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('min_age')->nullable();
            $table->unsignedTinyInteger('max_age')->nullable();
            $table->string('location_preference', 80)->nullable();
            $table->foreignId('dating_intention_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();
        });
        DB::statement('ALTER TABLE dating_preferences ADD CONSTRAINT dating_preference_age CHECK (
            (min_age IS NULL AND max_age IS NULL)
            OR (min_age IS NOT NULL AND max_age IS NOT NULL AND min_age >= 18 AND max_age BETWEEN min_age AND 120)
        )');
        Schema::create('dating_preference_interest', function (Blueprint $table) {
            $table->foreignId('dating_preference_id')->constrained()->cascadeOnDelete();
            $table->foreignId('interest_id')->constrained()->cascadeOnDelete();
            $table->primary(['dating_preference_id', 'interest_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dating_preference_interest');
        Schema::dropIfExists('dating_preferences');
    }
};
