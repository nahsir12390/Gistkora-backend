<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->uuid('submission_id')->nullable();
            $table->string('submission_hash', 64)->nullable();
            $table->unique(['author_id', 'submission_id'], 'posts_author_submission_unique');
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropUnique('posts_author_submission_unique');
            $table->dropColumn(['submission_id', 'submission_hash']);
        });
    }
};
