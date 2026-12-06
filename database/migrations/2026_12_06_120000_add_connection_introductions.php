<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connections', function (Blueprint $table): void {
            $table->string('introduction', 240)->nullable();
        });

        Schema::create('connection_introduction_reports', function (Blueprint $table): void {
            $table->id();
            // Retain the report even when the pending connection is removed.
            $table->unsignedBigInteger('connection_id')->unique();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('target_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 32);
            $table->enum('status', ['open', 'in_review', 'resolved', 'dismissed'])->default('open');
            $table->text('evidence');
            $table->index(['status', 'created_at']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connection_introduction_reports');
        Schema::table('connections', function (Blueprint $table): void {
            $table->dropColumn('introduction');
        });
    }
};
