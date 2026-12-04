<?php

use App\Services\PermissionTree;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Splits the Settings permissions into parts: Theme & colour, Logo & favicon and Desktop popups, each with its own actions. */
return new class extends Migration
{
    public function up(): void
    {
        PermissionTree::addSettingsModule();
    }

    public function down(): void
    {
        foreach (['a_settings_theme', 'a_settings_brand', 'a_settings_popup'] as $slug) {
            $id = DB::table('permission_modules')->where('slug', $slug)->value('id');
            if ($id) {
                DB::table('permission_actions')->where('module_id', $id)->delete();
                DB::table('permission_modules')->where('id', $id)->delete();
            }
        }
    }
};
