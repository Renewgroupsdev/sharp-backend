<?php

namespace App\Support;

use App\Models\User;
use App\Services\PermissionTree;

/**
 * Who may call which mobile endpoint, taken from Roles & Permissions (the same tree the web portal's menu and buttons use).
 * Each rule is [module, action]: `module` is the view permission (a slug in forRole()['modules']), `action` an optional slug in
 * forRole()['actions']. "a|b" means any one of them. A role that fails a rule gets 403 "Unauthorized access.".
 * The role checks and data scoping inside the controllers still apply on top of this.
 *
 * Endpoints without a rule are open to every signed-in role (their own dashboard, profile, notifications, uploads).
 */
final class MobileAccess
{
    public const DENIED = 'Unauthorized access.';

    /** Routes under {role_id} that need no rule: they only touch the signed-in person's own data. */
    public const OPEN = [
        'GET dashboard', 'GET profile', 'GET notifications', 'GET notifications/unread-count', 'POST notifications/read-all',
        'POST notifications/{id}/read', 'POST uploads', 'GET permissions', 'GET access',
    ];

    /** @return array<string, array{0: string, 1?: string}> keyed "METHOD path" (path as in routes/mobile_app.php, after {role_id}/) */
    public static function rules(): array
    {
        $rules = [
            // Users and a student's profile tabs
            'GET users' => ['a_users'], 'GET users/form' => ['a_users'], 'GET users/{id}' => ['a_users'],
            'POST users' => ['a_users', 'a_users.create'], 'PUT users/{id}' => ['a_users', 'a_users.edit'],
            'DELETE users/{id}' => ['a_users', 'a_users.delete'],
            'POST users/{id}/status' => ['a_users_acct', 'a_users_acct.suspend'],
            'POST users/{id}/reset-password' => ['a_users_acct', 'a_users_acct.reset'],
            'GET users/{id}/learning' => ['a_users_learning'], 'GET users/{id}/attendance' => ['a_users_attend'], 'GET users/{id}/certificates' => ['a_users_certs'],

            // Institutes and batches
            'GET institutes' => ['a_orgs_inst'], 'GET institutes/form' => ['a_orgs_inst'],
            'POST institutes' => ['a_orgs_inst', 'a_orgs_inst.add'], 'PUT institutes/{id}' => ['a_orgs_inst', 'a_orgs_inst.change'],
            'DELETE institutes/{id}' => ['a_orgs_inst', 'a_orgs_inst.remove'],
            'GET batches' => ['a_orgs_batch'], 'GET batches/form' => ['a_orgs_batch'],
            'POST batches' => ['a_orgs_batch', 'a_orgs_batch.add'], 'PUT batches/{id}' => ['a_orgs_batch', 'a_orgs_batch.change'],
            'DELETE batches/{id}' => ['a_orgs_batch', 'a_orgs_batch.remove'],

            // Attendance
            'GET attendance/reports' => ['a_attend_reports'],
            'POST attendance/reports/bulk-mark' => ['a_attend_reports', 'a_attend_reports.mark'],
            'POST attendance/reports/{id}/mark' => ['a_attend_reports', 'a_attend_reports.mark'],
            'GET attendance/unmarked' => ['a_attend_manual'],
            'POST attendance/manual' => ['a_attend_manual', 'a_attend_manual.mark|a_attend_manual.bulk'],
            'GET attendance/actors' => ['a_attend_manual|a_attend_reports'], 'GET attendance/reasons' => ['a_attend_manual|a_attend_reports'],

            // Certificates
            'GET certificates' => ['a_certs_list'], 'GET certificates/{id}' => ['a_certs_list'],
            'POST certificates/{id}/approve' => ['a_certs_list', 'a_certs_list.issue'],
            'POST certificates/{id}/reject' => ['a_certs_list', 'a_certs_list.reject'],
            'GET certificates/mine' => ['a_certs_list'],
            'POST certificates/{id}/review' => ['a_certs_review', 'a_certs_review.approve|a_certs_review.return'],
            'POST certificates/{id}/cancel' => ['a_certs_list', 'a_certs_list.cancel'],
            'GET certificates/{id}/download' => ['a_certs_list', 'a_certs_list.download'],
            'DELETE certificates/{id}' => ['a_certs_list', 'a_certs_list.reject'],

            // Courses
            'GET courses' => ['a_courses_list'], 'GET courses/{id}' => ['a_courses_list'], 'GET courses/{id}/students' => ['a_courses_list'],
            'POST courses/{id}/approve' => ['a_courses_list', 'a_courses_list.edit'],
            'POST courses/{id}/restore' => ['a_courses_deleted', 'a_courses_deleted.restore'],
            'DELETE courses/{id}' => ['a_courses_list', 'a_courses_list.delete'],
            'GET course-categories' => ['a_courses_categories'],

            // Submissions
            'GET submissions/quizzes' => ['a_assess_subs'], 'GET submissions/assessments' => ['a_assess_subs'], 'GET submissions/assignments' => ['a_assess_subs'],
            'GET submissions/attempts/{attempt_id}' => ['a_assess_subs|a_attempts'],
            'POST submissions/attempts/{attempt_id}/answers/{answer_id}/mark' => ['a_attempts_marking', 'a_attempts_marking.mark'],

            // Gallery
            'GET gallery/events' => ['a_gallery'], 'GET gallery/events/{id}' => ['a_gallery'],
            'POST gallery/events' => ['a_gallery_media', 'a_gallery_media.upload'],
            'POST gallery/events/{id}/items' => ['a_gallery_media', 'a_gallery_media.upload|a_gallery_albums.addto'],
            'PUT gallery/events/{id}/items/{item_id}' => ['a_gallery_media', 'a_gallery_media.details'],
            'DELETE gallery/events/{id}/items/{item_id}' => ['a_gallery_media', 'a_gallery_media.remove'],
            'DELETE gallery/events/{id}' => ['a_gallery_albums', 'a_gallery_albums.remove'],

            // Chat and community groups
            'GET chat/conversations' => ['a_comms'], 'GET chat/people' => ['a_comms'], 'GET chat/pinned' => ['a_comms'],
            'GET chat/conversations/{id}' => ['a_comms'], 'GET chat/conversations/{id}/messages' => ['a_comms'],
            'POST chat/conversations' => ['a_comms_groups', 'a_comms_groups.start'],
            'PUT chat/conversations/{id}' => ['a_comms_groups', 'a_comms_groups.rename'],
            'DELETE chat/conversations/{id}' => ['a_comms_groups', 'a_comms_groups.remove'],
            'POST chat/conversations/{id}/pin' => ['a_comms'], 'POST chat/conversations/{id}/unpin' => ['a_comms'], 'POST chat/conversations/{id}/read' => ['a_comms'],
            'POST chat/conversations/{id}/members' => ['a_comms_groups', 'a_comms_groups.members'],
            'DELETE chat/conversations/{id}/members/{user_id}' => ['a_comms_groups', 'a_comms_groups.members'],
            'POST chat/conversations/{id}/messages' => ['a_comms_chat', 'a_comms_chat.send'],
            'DELETE chat/conversations/{id}/messages/{message_id}' => ['a_comms'],
            'POST chat/conversations/{id}/messages/{message_id}/pin' => ['a_comms'], 'POST chat/conversations/{id}/messages/{message_id}/unpin' => ['a_comms'],

            // Roles
            'GET roles' => ['a_roles'],
        ];

        // Assignments, assessments and quizzes share one shape; question groups and the question bank are shared by all three.
        foreach (['assignment' => 'assignments', 'assessment' => 'assessments', 'quiz' => 'quizzes'] as $kind => $path) {
            $m = "a_assess_$kind";
            $rules += [
                "GET $path" => ['a_assess'], "GET $path/{id}" => ['a_assess'], "GET $path/{id}/settings" => [$m],
                "PUT $path/{id}/settings" => [$m, "a_assess_setup.save|$m.edit"], "DELETE $path/{id}" => [$m, "$m.delete"],
            ];
        }
        $rules['GET assignments/{id}/download'] = ['a_assess'];
        foreach (['assessment', 'quiz'] as $kind) {
            $rules += [
                "GET $kind-groups" => ['a_assess_groups'], "DELETE $kind-groups/{id}" => ['a_assess_groups', 'a_assess_groups.delete'],
                "GET $kind-questions" => ['a_assess_bank'], "DELETE $kind-questions/{id}" => ['a_assess_bank', 'a_assess_bank.delete'],
            ];
        }

        return $rules;
    }

    /**
     * @param  array{modules: list<string>, actions: list<string>}  $perm
     * @param  array{0: string, 1?: string}  $rule
     */
    public static function allows(array $perm, array $rule): bool
    {
        $has = fn (string $expr, array $set) => collect(explode('|', $expr))->contains(fn (string $s) => in_array($s, $set, true));

        return $has($rule[0], $perm['modules']) && (! isset($rule[1]) || $has($rule[1], $perm['actions']));
    }

    public static function permissionsOf(User $user): array
    {
        return app(PermissionTree::class)->forRole($user->role->value);
    }
}
