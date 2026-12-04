<?php

use App\Services\PermissionTree as P;

// Attendance Management: parts follow the page. Defaults equal what each role can do today.
$staff = ['super_admin', 'admin', 'mentor'];                          // roles whose UI shows the marking controls (a_attend.create / edit)
$viewers = ['super_admin', 'admin', 'ob', 'mentor', 'institution', 'student']; // roles that open the module

return [
    'a_attend' => [
        'sub_modules' => [
            P::part('a_attend_reports', 'Attendance reports', 'bi-list-check', $viewers, [
                P::action('a_attend_reports.mark', 'Mark student reports present / absent', $staff),
                P::action('a_attend_reports.update', 'Update a manual mark', $staff),
                P::action('a_attend_reports.export', 'Export attendance list', $viewers),
            ]),
            P::part('a_attend_manual', 'Manual attendance', 'bi-pencil-square', $viewers, [
                P::action('a_attend_manual.mark', 'Mark one student manually', $staff),
                P::action('a_attend_manual.bulk', 'Bulk mark attendance', $staff),
            ]),
        ],
    ],
];
