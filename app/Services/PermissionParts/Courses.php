<?php
// Course Management parts. Defaults mirror the existing backend role middleware (writes: super_admin, admin, ob;
// modules/lessons/files also mentor, scoped to their own courses in the controller).
use App\Services\PermissionTree as P;

$staff = ['super_admin', 'admin', 'ob'];
$editors = ['super_admin', 'admin', 'ob', 'mentor'];

return [
    'a_courses' => [
        'sub_modules' => [
            P::part('a_courses_list', 'Course list & details', 'bi-journal-bookmark', P::EVERYONE, [
                P::action('a_courses_list.create', 'Add course', $staff),
                P::action('a_courses_list.edit', 'Edit course', $staff),
                P::action('a_courses_list.delete', 'Delete course (move to Deleted)', $staff),
                P::action('a_courses_list.invite', 'Invite students', $staff),
                P::action('a_courses_list.export', 'Export course list', P::EVERYONE),
            ]),
            P::part('a_courses_categories', 'Course categories', 'bi-tags', P::EVERYONE, [
                P::action('a_courses_categories.create', 'Add category', $staff),
                P::action('a_courses_categories.edit', 'Edit category', $staff),
                P::action('a_courses_categories.status', 'Switch category active / inactive', $staff),
                P::action('a_courses_categories.delete', 'Delete category', $staff),
            ]),
            P::part('a_courses_deleted', 'Deleted courses', 'bi-trash3', P::EVERYONE, [
                P::action('a_courses_deleted.restore', 'Restore course', $staff),
                P::action('a_courses_deleted.purge', 'Delete course permanently', $staff),
            ]),
            P::part('a_courses_modules', 'Modules, lessons & files', 'bi-list-nested', P::EVERYONE, [
                P::action('a_courses_modules.add_module', 'Add module', $editors),
                P::action('a_courses_modules.edit_module', 'Edit module', $editors),
                P::action('a_courses_modules.delete_module', 'Delete module', $editors),
                P::action('a_courses_modules.add_lesson', 'Add lesson', $editors),
                P::action('a_courses_modules.edit_lesson', 'Edit lesson', $editors),
                P::action('a_courses_modules.delete_lesson', 'Delete lesson', $editors),
                P::action('a_courses_modules.upload_file', 'Upload lesson files', $editors),
            ]),
            P::part('a_courses_feedback', 'Course feedback', 'bi-chat-left-text', P::EVERYONE, [
                P::action('a_courses_feedback.write', 'Write mentor feedback on a student', $editors),
            ]),
        ],
    ],
];
