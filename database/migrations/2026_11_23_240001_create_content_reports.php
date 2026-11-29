<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('post_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('comment_id')->nullable();
            $table->unsignedBigInteger('target_slot')->virtualAs('IFNULL(comment_id, 0)');
            $table->string('reason', 32);
            $table->enum('status', ['open', 'in_review', 'resolved', 'dismissed'])->default('open');
            $table->timestamps();
            $table->foreign(['post_id', 'comment_id'])->references(['post_id', 'id'])->on('post_comments')->cascadeOnDelete();
            $table->unique(['reporter_id', 'post_id', 'target_slot', 'reason'], 'content_reports_unique_reason');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_reports');
    }
};
