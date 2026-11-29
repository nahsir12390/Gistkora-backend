<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('private_message_audio', function (Blueprint $table) {
            $table->foreignId('message_id')->primary()->constrained('private_messages')->cascadeOnDelete();
            $table->string('object_key')->unique();
            $table->char('source_hash', 64);
            $table->unsignedInteger('duration_ms');
            $table->unsignedInteger('size_bytes');
            $table->string('mime_type', 32);
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('push_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('session_id')->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->uuid('device_id');
            $table->enum('platform', ['android', 'ios']);
            $table->char('token_hash', 64)->unique();
            $table->text('encrypted_token');
            $table->timestamp('last_active_at')->useCurrent();
            $table->timestamps();
            $table->unique(['user_id', 'device_id']);
        });
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            foreach (['messages', 'connections', 'dating', 'feed', 'communities'] as $field) {
                $table->boolean($field)->default(true);
            }
            $table->boolean('push')->default(false);
        });
        Schema::create('in_app_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 32);
            $table->unsignedBigInteger('subject_id');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['user_id', 'category', 'subject_id'], 'in_app_notification_unique');
            $table->index(['user_id', 'read_at', 'id']);
        });
        Schema::create('push_deliveries', function (Blueprint $table) {
            $table->foreignId('notification_id')->constrained('in_app_notifications')->cascadeOnDelete();
            $table->foreignId('device_id')->constrained('push_devices')->cascadeOnDelete();
            $table->string('outcome', 20);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('updated_at')->useCurrent();
            $table->primary(['notification_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
        Schema::dropIfExists('in_app_notifications');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('push_devices');
        Schema::dropIfExists('private_message_audio');
    }
};
