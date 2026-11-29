<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dating_intentions', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name', 100);
        });
        Schema::create('dating_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('dating_intention_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('biography', 500)->nullable();
            $table->string('participation', 12)->default('opted_out');
            $table->string('visibility', 12)->default('hidden');
            $table->timestamps();
            $table->index(['participation', 'visibility', 'id']);
        });
        DB::statement("ALTER TABLE dating_profiles ADD CONSTRAINT dating_profile_state CHECK (
            participation IN ('opted_out', 'active', 'paused')
            AND visibility IN ('hidden', 'discoverable')
            AND (participation <> 'opted_out' OR visibility = 'hidden')
        )");
        DB::table('dating_intentions')->insert([
            ['slug' => 'serious-relationship', 'name' => 'Serious relationship'],
            ['slug' => 'casual-dating', 'name' => 'Casual dating'],
            ['slug' => 'friendship-first', 'name' => 'Friendship leading to a relationship'],
            ['slug' => 'exploring-connections', 'name' => 'Exploring connections'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('dating_profiles');
        Schema::dropIfExists('dating_intentions');
    }
};
