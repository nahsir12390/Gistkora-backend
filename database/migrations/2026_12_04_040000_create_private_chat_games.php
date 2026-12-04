<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_chat_games', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('conversation_id')->constrained('private_conversations')->cascadeOnDelete();
            $table->foreignId('invited_by')->constrained('users')->cascadeOnDelete();
            $table->uuid('invitation_id');
            $table->string('kind', 16);
            $table->string('status', 16);
            $table->unsignedInteger('revision')->default(0);
            $table->json('state');
            $table->timestamps();
            $table->unique(['conversation_id', 'invited_by', 'invitation_id'], 'private_game_invitation_key');
            $table->index(['conversation_id', 'id']);
        });
        Schema::create('private_game_commands', function (Blueprint $table): void {
            $table->foreignId('game_id')->constrained('private_chat_games')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('fingerprint', 64);
            $table->primary(['game_id', 'user_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('private_game_commands');
        Schema::dropIfExists('private_chat_games');
    }
};
