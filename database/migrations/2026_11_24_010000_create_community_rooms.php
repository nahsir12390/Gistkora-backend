<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('community_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('community_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 64);
            $table->string('name', 80);
            $table->enum('status', ['active', 'closed'])->default('active');
            $table->timestamps();
            $table->unique(['community_id', 'slug']);
        });
        Schema::create('room_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('room_id')->constrained('community_rooms')->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('client_message_id');
            $table->text('body');
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['room_id', 'author_id', 'client_message_id'], 'room_message_retry_unique');
            $table->index(['room_id', 'deleted_at', 'id']);
        });
        Schema::create('room_message_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained('room_messages')->cascadeOnDelete();
            $table->foreignId('reporter_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 32);
            $table->enum('status', ['open', 'in_review', 'resolved', 'dismissed'])->default('open');
            $table->timestamps();
            $table->unique(['message_id', 'reporter_id', 'reason']);
            $table->index(['status', 'created_at']);
        });
        Schema::table('community_moderation_actions', function (Blueprint $table) {
            $table->foreignId('room_message_id')->nullable()->constrained('room_messages')->nullOnDelete();
        });

        $now = now();
        $timestamp = DB::connection()->getDriverName() === 'pgsql' ? 'CAST(? AS timestamp)' : '?';
        DB::table('community_rooms')->insertUsing(
            ['community_id', 'slug', 'name', 'created_at', 'updated_at'],
            DB::table('communities')->where('status', 'active')->select('id')
                ->selectRaw("? as slug, ? as name, {$timestamp} as created_at, {$timestamp} as updated_at", ['general', 'General', $now, $now]),
        );
    }

    public function down(): void
    {
        Schema::table('community_moderation_actions', fn (Blueprint $table) => $table->dropConstrainedForeignId('room_message_id'));
        Schema::dropIfExists('room_message_reports');
        Schema::dropIfExists('room_messages');
        Schema::dropIfExists('community_rooms');
    }
};
