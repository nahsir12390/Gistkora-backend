<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moderation_cases', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 24);
            $table->unsignedBigInteger('report_id');
            $table->string('type', 32);
            $table->string('category', 32);
            $table->string('priority', 12)->default('normal');
            $table->string('status', 24)->default('open');
            $table->foreignId('assigned_id')->nullable()->constrained('administrators')->restrictOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['source', 'report_id']);
            $table->index(['status', 'priority', 'id']);
            $table->index(['assigned_id', 'status', 'id']);
        });
        Schema::create('moderation_conflicts', function (Blueprint $table): void {
            $table->foreignId('case_id')->constrained('moderation_cases')->restrictOnDelete();
            $table->foreignId('administrator_id')->constrained()->restrictOnDelete();
            $table->primary(['case_id', 'administrator_id']);
        });
        Schema::create('moderation_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('case_id')->constrained('moderation_cases')->restrictOnDelete();
            $table->foreignId('administrator_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->uuid('operation')->unique();
            $table->string('action', 32);
            $table->string('reason', 32);
            $table->text('internal_note')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });
        Schema::create('account_restrictions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('decision_id')->unique()->constrained('moderation_decisions')->restrictOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->index(['ended_at', 'expires_at']);
            $table->index(['user_id', 'ended_at']);
        });
        Schema::create('moderation_appeals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('decision_id')->unique()->constrained('moderation_decisions')->restrictOnDelete();
            $table->foreignId('reviewer_id')->nullable()->constrained('administrators')->restrictOnDelete();
            $table->text('explanation');
            $table->string('status', 24)->default('submitted');
            $table->string('outcome_reason', 32)->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });
        Schema::create('essential_account_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('decision_id')->nullable()->constrained('moderation_decisions')->restrictOnDelete();
            $table->string('type', 32);
            $table->timestamps();
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['essential_account_notices', 'moderation_appeals', 'account_restrictions', 'moderation_decisions', 'moderation_conflicts', 'moderation_cases'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
