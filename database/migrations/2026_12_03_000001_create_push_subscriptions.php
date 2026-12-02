<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per browser a person allowed desktop notifications on.
        Schema::create('push_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->string('public_key');
            $table->string('auth_token');
            $table->string('content_encoding', 20)->default('aes128gcm');
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();
        });

        // The server's own VAPID key pair, made on first use (the private half is stored encrypted).
        Schema::table('realtime_settings', function (Blueprint $table) {
            $table->string('vapid_public_key')->nullable();
            $table->text('vapid_private_key')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('realtime_settings', function (Blueprint $table) {
            $table->dropColumn(['vapid_public_key', 'vapid_private_key']);
        });
        Schema::dropIfExists('push_subscriptions');
    }
};
