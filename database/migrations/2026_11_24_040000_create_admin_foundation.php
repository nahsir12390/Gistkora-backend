<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('administrators', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role', 32);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('session_version')->default(1);
            $table->text('app_authentication_secret')->nullable();
            $table->text('app_authentication_recovery_codes')->nullable();
            $table->timestamps();
            $table->index(['role', 'active']);
        });
        Schema::create('administrator_access_lock', fn (Blueprint $table) => $table->unsignedTinyInteger('id')->primary());
        DB::table('administrator_access_lock')->insert(['id' => 1]);
        Schema::create('administrator_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('administrator_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 64);
            $table->string('target', 32);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('reason', 250)->nullable();
            $table->string('outcome', 16);
            $table->uuid('correlation_id');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['administrator_id', 'id']);
        });
        Schema::table('interests', fn (Blueprint $table) => $table->boolean('active')->default(true));
    }

    public function down(): void
    {
        Schema::table('interests', fn (Blueprint $table) => $table->dropColumn('active'));
        Schema::dropIfExists('administrator_audits');
        Schema::dropIfExists('administrator_access_lock');
        Schema::dropIfExists('administrators');
    }
};
