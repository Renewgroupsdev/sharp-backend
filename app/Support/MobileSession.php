<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;
use App\Services\PermissionTree;

/** What the app needs right after sign-in and at splash: the user, what the role may use, the side menu and the bottom tabs. */
final class MobileSession
{
    /**
     * key => [label, icon, module, roles]. The order is the order of the side menu. An item shows when the role holds its `module`
     * on Roles & Permissions (the same tree the web portal's menu uses) and, where `roles` is set, is one of those roles.
     */
    private const MENU = [
        'home' => ['Home', 'home', null, null],
        'users' => ['User Management', 'users', 'a_users', null],
        'colleges' => ['Institutes', 'institute', 'a_orgs_inst', null],
        'batches' => ['Batches', 'batch', 'a_orgs_batch', null],
        'attendance' => ['Attendance', 'attendance', 'a_attend_reports', self::NOT_STUDENT],
        'certificates' => ['Certificates', 'certificate', 'a_certs_list', self::NOT_STUDENT],
        'course_list' => ['Course Management', 'course', 'a_courses_list', null],
        'assignments' => ['Assignments', 'assignment', 'a_assess', null],
        'assessments' => ['Assessments', 'assessment', 'a_assess', null],
        'quiz' => ['Quizzes', 'quiz', 'a_assess', null],
        'submissions' => ['Submissions', 'submission', 'a_assess_subs', null],
        'unlock_module' => ['Unlock Module', 'unlock', 'a_learn_unlock', null],
        'my_learning' => ['My Learning', 'course', 'a_learn', ['student']],
        'my_attendance' => ['My Attendance', 'attendance', 'a_attend', ['student']],
        'my_certificates' => ['My Certificates', 'certificate', 'a_certs_list', ['student']],
        'gallery' => ['Gallery', 'gallery', 'a_gallery', null],
        'community' => ['Community', 'chat', 'a_comms', null],
        'profile' => ['Profile', 'profile', null, null],
    ];

    private const NOT_STUDENT = ['super_admin', 'admin', 'ob', 'mentor', 'trainer', 'member', 'institution'];
    /** Bottom tabs. */
    private const NAV = ['home', 'community', 'profile'];

    /** Shortcuts on the home screen, by role. */
    private const QUICK = [
        'super_admin' => ['users', 'attendance', 'certificates', 'course_list'],
        'admin' => ['users', 'attendance', 'certificates', 'course_list'],
        'ob' => ['users', 'attendance', 'certificates', 'batches'],
        'mentor' => ['attendance', 'submissions', 'certificates', 'unlock_module'],
        'student' => ['my_learning', 'my_attendance', 'my_certificates', 'community'],
        'institution' => ['users', 'certificates', 'community', 'gallery'],
        'trainer' => ['gallery', 'community', 'profile'],
        'member' => ['gallery', 'community', 'profile'],
    ];

    /** @return array{user: array, permissions: array, menu: list<array>, nav: list<array>} */
    public static function payload(User $user): array
    {
        $perms = app(PermissionTree::class)->forRole($user->role->value);

        return [
            'user' => self::user($user),
            'permissions' => $perms,
            'menu' => self::menu($user->role, $perms),
            'nav' => self::nav(),
        ];
    }

    public static function user(User $user): array
    {
        $user->loadMissing(['college:id,name', 'batch:id,name']);

        return [
            'id' => (string) $user->id,
            'emp_code' => $user->public_id,
            'name' => $user->name,
            'username' => $user->username,
            'role' => $user->role->value,
            'role_id' => MobileRoleId::of($user->role),
            'role_name' => self::roleLabel($user->role),
            'email' => $user->email,
            'phone' => $user->mobile,
            'avatar' => AvatarStore::url($user->avatar_url),
            'initials' => $user->avatar_initials,
            'institute_id' => $user->college_id ? (string) $user->college_id : null,
            'institute' => $user->college?->name,
            'batch_id' => $user->batch_id ? (string) $user->batch_id : null,
            'batch' => $user->batch?->name,
            'status' => $user->status->value,
            'must_change_password' => (bool) $user->must_change_password,
        ];
    }

    public static function roleLabel(Role $role): string
    {
        return match ($role) {
            Role::SuperAdmin => 'Super Admin',
            Role::Ob => 'OB',
            default => ucfirst($role->value),
        };
    }

    /**
     * @param  array{modules: list<string>}|null  $perms  what the role may use; looked up when not given
     * @return list<array{key: string, label: string, icon: string}>
     */
    public static function menu(Role $role, ?array $perms = null): array
    {
        $perms ??= app(PermissionTree::class)->forRole($role->value);
        $items = [];
        foreach (self::MENU as $key => [$label, $icon, $module, $roles]) {
            $allowed = ($module === null || in_array($module, $perms['modules'], true)) && ($roles === null || in_array($role->value, $roles, true));
            if ($allowed) {
                $items[] = compact('key', 'label', 'icon');
            }
        }

        return $items;
    }

    /** @return list<array{key: string, label: string, icon: string}> */
    public static function nav(): array
    {
        return array_map(fn (string $key) => ['key' => $key, 'label' => self::MENU[$key][0], 'icon' => self::MENU[$key][1]], self::NAV);
    }

    /** @return list<array{key: string, label: string, icon: string}> */
    public static function quickActions(Role $role): array
    {
        $allowed = array_column(self::menu($role), null, 'key');

        return array_values(array_filter(array_map(fn (string $key) => $allowed[$key] ?? null, self::QUICK[$role->value] ?? [])));
    }
}
