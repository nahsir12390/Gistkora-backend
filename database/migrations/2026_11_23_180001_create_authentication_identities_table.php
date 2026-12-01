<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authentication_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('subject', 255)->collation(DB::connection()->getDriverName() === 'pgsql' ? 'C' : 'utf8mb4_bin');
            $table->unique(['provider', 'subject']);
            $table->unique(['user_id', 'provider']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('authentication_identities');
    }
};
