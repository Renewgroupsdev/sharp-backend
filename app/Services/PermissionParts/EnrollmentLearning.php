<?php
// Parts of Enrollment (a_enroll) and Learning & Unlock Module (a_learn). Defaults equal what each role can do today.
use App\Services\PermissionTree as P;

$staff = ['super_admin', 'admin', 'ob', 'mentor'];

return [
    'a_enroll' => [
        'sub_modules' => [
            P::part('a_enroll_list', 'Enrollment list & cards', 'bi-list-ul', $staff, [
                P::action('a_enroll_list.add', 'New enrollment', P::ALL),
                P::action('a_enroll_list.import', 'Import enrollments (CSV)', P::ALL),
                P::action('a_enroll_list.copy', 'Copy to batches', P::ALL),
                P::action('a_enroll_list.remove', 'Remove enrollments', P::ALL),
                P::action('a_enroll_list.export', 'Export enrollment list', $staff),
            ]),
            P::part('a_enroll_calendar', 'Enrollment calendar', 'bi-calendar3', $staff),
            P::part('a_enroll_members', 'Enrolled students & mentors', 'bi-people', $staff, [
                P::action('a_enroll_members.export', 'Export students & mentors (CSV)', $staff),
            ]),
            P::part('a_enroll_detail', 'Enrollment detail', 'bi-box-arrow-up-right', $staff, [
                P::action('a_enroll_detail.export', 'Export enrollment detail (CSV)', $staff),
                P::action('a_enroll_detail.generate', 'Generate certificates', P::ALL),
                P::action('a_enroll_detail.decide', 'Issue / reject certificates', P::ALL),
            ]),
            P::part('a_enroll_history', 'Enrollment history', 'bi-clock-history', $staff),
        ],
    ],
    'a_learn' => [
        'sub_modules' => [
            P::part('a_learn_records', 'Learning records', 'bi-collection-play', ['super_admin', 'admin', 'ob', 'mentor', 'institution'], [
                P::action('a_learn_records.add', 'Add record', P::ALL),
                P::action('a_learn_records.update', 'Edit progress', P::ALL),
                P::action('a_learn_records.reset', 'Reset progress', P::ALL),
                P::action('a_learn_records.export', 'Export learning records', $staff),
            ]),
            P::part('a_learn_report', 'Progress report', 'bi-bar-chart-line', $staff),
            P::part('a_learn_unlock', 'Unlock module', 'bi-unlock', $staff, [
                P::action('a_learn_unlock.unlock', 'Unlock a module early', $staff),
                P::action('a_learn_unlock.relock', 'Lock a module again', $staff),
            ]),
        ],
    ],
];
