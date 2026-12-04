<?php

use App\Services\PermissionTree;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Adds the parts and actions of every module (app/Services/PermissionParts) to the Roles & Permissions tree. A new action that
 * replaces a create / edit / delete check the pages used before takes over whatever that check was set to in this database,
 * so no role gains or loses anything until an admin changes it.
 */
return new class extends Migration
{
    /** new action => the action whose roles it inherits */
    private const INHERIT = [
        'a_courses_list.create' => 'a_courses.create', 'a_courses_list.edit' => 'a_courses.edit', 'a_courses_list.invite' => 'a_courses.edit', 'a_courses_list.delete' => 'a_courses.delete',
        'a_courses_categories.create' => 'a_courses.create', 'a_courses_categories.edit' => 'a_courses.edit', 'a_courses_categories.status' => 'a_courses.edit', 'a_courses_categories.delete' => 'a_courses.delete',
        'a_courses_deleted.restore' => 'a_courses.edit', 'a_courses_deleted.purge' => 'a_courses.delete',
        'a_orgs_inst.add' => 'a_orgs.create', 'a_orgs_inst.change' => 'a_orgs.edit', 'a_orgs_inst.remove' => 'a_orgs.delete',
        'a_orgs_batch.add' => 'a_orgs.create', 'a_orgs_batch.change' => 'a_orgs.edit', 'a_orgs_batch.remove' => 'a_orgs.delete',
        'a_certs_tpl.create' => 'a_certs.create', 'a_certs_tpl.edit' => 'a_certs.edit', 'a_certs_tpl.delete' => 'a_certs.delete',
        'a_gallery_media.upload' => 'a_gallery.create', 'a_gallery_media.details' => 'a_gallery.edit', 'a_gallery_media.remove' => 'a_gallery.delete',
        'a_gallery_albums.addto' => 'a_gallery.create', 'a_gallery_albums.remove' => 'a_gallery.delete',
        'a_comms_groups.start' => 'a_comms.create', 'a_comms_groups.rename' => 'a_comms.edit', 'a_comms_groups.remove' => 'a_comms.delete',
        'a_attend_reports.mark' => 'a_attend.create', 'a_attend_reports.update' => 'a_attend.edit',
        'a_attend_manual.mark' => 'a_attend.create', 'a_attend_manual.bulk' => 'a_attend.create',
    ];

    public function up(): void
    {
        $before = DB::table('permission_actions')->pluck('slug')->all();
        PermissionTree::syncMissing();

        $roles = DB::table('permission_actions')->whereIn('slug', array_unique(array_values(self::INHERIT)))->pluck('roles', 'slug');
        foreach (self::INHERIT as $new => $old) {
            if (! in_array($new, $before, true) && isset($roles[$old])) {
                DB::table('permission_actions')->where('slug', $new)->update(['roles' => $roles[$old], 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // The nodes stay: removing them would also drop grants an admin may have set on them since.
    }
};
