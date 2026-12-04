<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gallery: whoever may upload events may now also edit and delete their own (the controller limits them to what they uploaded);
 * Admin and Super Admin manage all. Delete actions that were still on the old Admin-only default go to the staff roles; ones an
 * administrator already changed are left alone.
 */
return new class extends Migration
{
    private const OLD = ['super_admin', 'admin'];

    private const NEW = ['super_admin', 'admin', 'ob'];

    public function up(): void
    {
        foreach (['a_gallery_media.remove', 'a_gallery_albums.remove'] as $slug) {
            $row = DB::table('permission_actions')->where('slug', $slug)->first();
            if ($row && json_decode($row->roles, true) === self::OLD) {
                DB::table('permission_actions')->where('slug', $slug)->update(['roles' => json_encode(self::NEW), 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        foreach (['a_gallery_media.remove', 'a_gallery_albums.remove'] as $slug) {
            DB::table('permission_actions')->where('slug', $slug)->update(['roles' => json_encode(self::OLD), 'updated_at' => now()]);
        }
    }
};
