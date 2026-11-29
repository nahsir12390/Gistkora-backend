<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moderation_case_notes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('case_id')->constrained('moderation_cases')->restrictOnDelete();
            $table->foreignId('administrator_id')->constrained()->restrictOnDelete();
            $table->text('body');
            $table->timestamps();
            $table->index(['case_id', 'id']);
        });
        Schema::table('administrator_audits', fn (Blueprint $table) => $table->index(['target', 'target_id', 'id'], 'administrator_audits_target_index'));
    }

    public function down(): void
    {
        Schema::table('administrator_audits', fn (Blueprint $table) => $table->dropIndex('administrator_audits_target_index'));
        Schema::dropIfExists('moderation_case_notes');
    }
};
