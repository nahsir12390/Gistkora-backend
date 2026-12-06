<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->string('dating_photo_revision', 36)->default('initial');
            $table->string('dating_bio_revision', 36)->default('initial');
            $table->string('dating_interests_revision', 36)->default('initial');
        });
        Schema::table('dating_profiles', function (Blueprint $table) {
            $table->string('main_photo_revision', 36)->nullable();
            $table->string('main_photo_grant', 36)->nullable();
            $table->string('main_bio_revision', 36)->nullable();
            $table->json('main_interest_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dating_profiles', fn (Blueprint $table) => $table->dropColumn([
            'main_photo_revision', 'main_photo_grant', 'main_bio_revision', 'main_interest_ids',
        ]));
        Schema::table('user_profiles', fn (Blueprint $table) => $table->dropColumn([
            'dating_photo_revision', 'dating_bio_revision', 'dating_interests_revision',
        ]));
    }
};
