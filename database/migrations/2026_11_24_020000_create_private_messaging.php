<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lower_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('higher_user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('last_message_id')->default(0);
            $table->timestamps();
            $table->unique(['lower_user_id', 'higher_user_id']);
        });
        DB::statement('ALTER TABLE private_conversations ADD CONSTRAINT private_conversations_ordered CHECK (lower_user_id < higher_user_id)');
        Schema::create('private_conversation_participants', function (Blueprint $table) {
            $table->foreignId('conversation_id')->constrained('private_conversations')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_delivered_id')->default(0);
            $table->unsignedBigInteger('last_read_id')->default(0);
            $table->boolean('archived')->default(false);
            $table->boolean('muted')->default(false);
            $table->primary(['conversation_id', 'user_id'], 'private_participants_primary');
            $table->index(['user_id', 'archived', 'conversation_id'], 'private_participants_inbox');
        });
        DB::statement('ALTER TABLE private_conversation_participants ADD CONSTRAINT private_receipts_ordered CHECK (last_read_id <= last_delivered_id)');
        Schema::create('private_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('private_conversations')->cascadeOnDelete();
            $table->unsignedBigInteger('sender_id');
            $table->foreign(['conversation_id', 'sender_id'], 'private_messages_sender_fk')
                ->references(['conversation_id', 'user_id'])->on('private_conversation_participants')->cascadeOnDelete();
            $table->uuid('client_message_id');
            $table->string('type', 16);
            $table->text('body');
            $table->timestamp('created_at');
            $table->softDeletes();
            $table->unique(['conversation_id', 'sender_id', 'client_message_id'], 'private_messages_retry_unique');
            $table->index(['conversation_id', 'id']);
            $table->index(['conversation_id', 'sender_id', 'deleted_at', 'id'], 'private_messages_unread');
        });
        Schema::create('private_message_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('private_messages')->cascadeOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 32);
            $table->enum('status', ['open', 'in_review', 'resolved', 'dismissed'])->default('open');
            $table->timestamps();
            $table->unique(['message_id', 'reporter_id', 'reason']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('private_message_reports');
        Schema::dropIfExists('private_messages');
        Schema::dropIfExists('private_conversation_participants');
        Schema::dropIfExists('private_conversations');
    }
};
