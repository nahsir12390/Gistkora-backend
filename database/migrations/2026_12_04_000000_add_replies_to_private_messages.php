<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('private_messages', function (Blueprint $table): void {
            $table->foreignId('reply_to_message_id')->nullable()->constrained('private_messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('private_messages', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reply_to_message_id');
        });
    }
};
