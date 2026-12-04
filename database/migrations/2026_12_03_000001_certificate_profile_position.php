<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Where the student's photo sits on the certificate, and whether it is round or square. */
    public function up(): void
    {
        Schema::table('certificate_settings', function (Blueprint $table) {
            $table->string('profile_position', 12)->default('center');
            $table->string('profile_shape', 8)->default('round');
        });
    }

    public function down(): void
    {
        Schema::table('certificate_settings', function (Blueprint $table) {
            $table->dropColumn(['profile_position', 'profile_shape']);
        });
    }
};
