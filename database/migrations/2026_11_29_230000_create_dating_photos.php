<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dating_photos', function (Blueprint $table) {
            $table->foreignId('dating_profile_id')->primary()->constrained()->cascadeOnDelete();
            $table->mediumText('encoded_photo');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dating_photos');
    }
};
