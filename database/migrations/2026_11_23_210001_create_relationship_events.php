<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relationship_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('peer_id')->constrained('users')->cascadeOnDelete();
            $table->string('event', 32);
            $table->timestamp('created_at');
            $table->index(['actor_id', 'peer_id', 'event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relationship_events');
    }
};
