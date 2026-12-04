<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('private_conversation_participants', function (Blueprint $table): void {
            $table->unsignedBigInteger('cleared_through_message_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('private_conversation_participants', function (Blueprint $table): void {
            $table->dropColumn('cleared_through_message_id');
        });
    }
};
