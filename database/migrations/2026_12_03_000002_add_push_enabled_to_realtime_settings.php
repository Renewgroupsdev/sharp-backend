<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Admin / Super Admin switch: desktop notifications are offered to, and sent to, everyone only while this is on.
        Schema::table('realtime_settings', function (Blueprint $table) {
            $table->boolean('push_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('realtime_settings', function (Blueprint $table) {
            $table->dropColumn('push_enabled');
        });
    }
};
