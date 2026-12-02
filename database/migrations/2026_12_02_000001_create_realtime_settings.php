<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The single row that says how live updates travel (Reverb or Firebase) and holds each provider's keys. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('realtime_settings', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 20)->default('reverb');
            $table->string('reverb_key')->nullable();
            $table->text('reverb_secret')->nullable();            // encrypted
            $table->string('firebase_api_key')->nullable();
            $table->string('firebase_project_id')->nullable();
            $table->string('firebase_database_url')->nullable();
            $table->string('firebase_app_id')->nullable();
            $table->string('firebase_auth_domain')->nullable();
            $table->text('firebase_database_secret')->nullable(); // encrypted legacy database secret (Project settings > Service accounts > Database secrets)
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('realtime_settings');
    }
};
