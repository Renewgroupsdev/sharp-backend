<?php

use App\Services\PermissionTree;
use Illuminate\Database\Migrations\Migration;

/** Adds the Export / Download actions (courses, enrollment, learning, submissions, notifications) to the Roles & Permissions tree. Each starts with the roles that could export before. */
return new class extends Migration
{
    public function up(): void
    {
        PermissionTree::syncMissing();
    }

    public function down(): void
    {
        // The nodes stay: removing them would also drop grants an admin may have set on them since.
    }
};
