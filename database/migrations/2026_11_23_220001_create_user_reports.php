<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 32);
            $table->enum('status', ['open', 'in_review', 'resolved', 'dismissed'])->default('open');
            $table->unique(['reporter_id', 'target_id', 'reason'], 'user_reports_unique_reason');
            $table->index(['status', 'created_at']);
            $table->timestamps();
        });
        DB::statement('ALTER TABLE user_reports ADD CONSTRAINT user_reports_distinct_users CHECK (reporter_id <> target_id)');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_reports');
    }
};
