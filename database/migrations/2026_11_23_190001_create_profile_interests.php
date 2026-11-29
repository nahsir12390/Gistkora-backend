<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interests', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 64)->unique();
            $table->string('name', 100);
        });

        Schema::create('profile_interest', function (Blueprint $table) {
            $table->foreignId('user_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('interest_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_profile_id', 'interest_id']);
            $table->index(['interest_id', 'user_profile_id']);
        });

        DB::table('interests')->insert([
            ['slug' => 'books', 'name' => 'Books'],
            ['slug' => 'cooking', 'name' => 'Cooking'],
            ['slug' => 'film', 'name' => 'Film'],
            ['slug' => 'fitness', 'name' => 'Fitness'],
            ['slug' => 'gaming', 'name' => 'Gaming'],
            ['slug' => 'music', 'name' => 'Music'],
            ['slug' => 'photography', 'name' => 'Photography'],
            ['slug' => 'sports', 'name' => 'Sports'],
            ['slug' => 'technology', 'name' => 'Technology'],
            ['slug' => 'travel', 'name' => 'Travel'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_interest');
        Schema::dropIfExists('interests');
    }
};
