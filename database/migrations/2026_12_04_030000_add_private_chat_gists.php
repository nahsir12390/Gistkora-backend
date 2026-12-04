<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('private_messages', function (Blueprint $table): void {
            $table->string('activity', 16)->nullable();
            $table->foreignId('shared_post_id')->nullable()->constrained('posts')->nullOnDelete();
        });
        Schema::create('private_saved_gists', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('private_conversations')->cascadeOnDelete();
            $table->foreignId('post_id')->constrained('posts')->cascadeOnDelete();
            $table->foreignId('saved_by_user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at');
            $table->unique(['conversation_id', 'post_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('private_saved_gists');
        Schema::table('private_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('shared_post_id');
            $table->dropColumn('activity');
        });
    }
};
