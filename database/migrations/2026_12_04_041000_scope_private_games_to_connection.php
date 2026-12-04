<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('private_chat_games', function (Blueprint $table): void {
            $table->foreignId('connection_id')->nullable()->constrained('connections')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('private_chat_games', fn (Blueprint $table) => $table->dropConstrainedForeignId('connection_id'));
    }
};
