<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('communities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('interest_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('slug', 80)->unique();
            $table->string('description', 1000)->nullable();
            $table->enum('visibility', ['public', 'private'])->default('private');
            $table->enum('membership_policy', ['open', 'approval'])->default('approval');
            $table->enum('status', ['pending', 'active', 'rejected', 'suspended'])->default('pending');
            $table->string('cover_key')->nullable();
            $table->timestamps();
            $table->index(['visibility', 'status', 'id']);
            $table->index(['interest_id', 'visibility', 'status', 'id']);
            $table->index(['name', 'id']);
        });
        Schema::create('community_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('role', ['owner', 'moderator', 'member'])->default('member');
            $table->enum('status', ['pending', 'active', 'rejected', 'removed'])->default('pending');
            $table->unique(['community_id', 'user_id']);
            $table->index(['community_id', 'status', 'id'], 'community_members_status_page');
            $table->timestamps();
        });
        Schema::create('community_moderation_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->string('reason', 500);
            $table->timestamp('created_at');
            $table->unsignedBigInteger('post_id')->nullable();
            $table->unsignedBigInteger('comment_id')->nullable();
            $table->index(['community_id', 'id']);
        });
        Schema::create('community_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 32);
            $table->enum('status', ['open', 'in_review', 'resolved', 'dismissed'])->default('open');
            $table->timestamps();
            $table->unique(['community_id', 'reporter_id', 'reason']);
            $table->index(['status', 'created_at']);
        });
        Schema::table('posts', function (Blueprint $table) {
            $table->foreignId('community_id')->nullable()->constrained()->restrictOnDelete();
            $table->index(['community_id', 'deleted_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dropForeign(['community_id']);
            $table->dropIndex(['community_id', 'deleted_at', 'id']);
            $table->dropColumn('community_id');
        });
        Schema::dropIfExists('community_reports');
        Schema::dropIfExists('community_moderation_actions');
        Schema::dropIfExists('community_memberships');
        Schema::dropIfExists('communities');
    }
};
