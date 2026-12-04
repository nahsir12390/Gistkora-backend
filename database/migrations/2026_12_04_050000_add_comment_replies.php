<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('post_comments', function (Blueprint $table): void {
            $table->foreignId('reply_to_comment_id')->nullable()->constrained('post_comments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('post_comments', fn (Blueprint $table) => $table->dropConstrainedForeignId('reply_to_comment_id'));
    }
};
