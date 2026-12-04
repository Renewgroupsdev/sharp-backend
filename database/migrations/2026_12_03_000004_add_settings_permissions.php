<?php

use App\Services\PermissionTree;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Adds the Settings module (its four tabs and two actions) to the Roles & Permissions tree. */
return new class extends Migration
{
    public function up(): void
    {
        PermissionTree::addSettingsModule();
    }

    public function down(): void
    {
        $id = DB::table('permission_modules')->where('slug', 'a_settings')->value('id');
        if ($id) {
            DB::table('permission_tabs')->where('module_id', $id)->delete();
            DB::table('permission_actions')->where('module_id', $id)->delete();
            DB::table('permission_modules')->where('id', $id)->delete();
        }
    }
};
