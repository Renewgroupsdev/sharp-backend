<?php

use App\Services\PermissionTree as P;

// User Management: the list, bulk upload, and the tabs of the user profile dialog. Defaults equal today's behaviour.
$mod = ['super_admin', 'admin', 'mentor', 'member', 'institution'];
$staff = ['super_admin', 'admin', 'mentor', 'institution']; // roles that hold Learning / Attendance / Certificates as well

return [
    'a_users' => [
        'sub_modules' => [
            P::part('a_users_list', 'User list', 'bi-people', $mod, [
                P::action('a_users_list.export', 'Export list', $mod),
            ]),
            P::part('a_users_bulk', 'Bulk upload', 'bi-upload', P::ALL, [
                P::action('a_users_bulk.upload', 'Upload users in bulk', P::ALL),
            ]),
            P::part('a_users_profile', 'Profile details & biography', 'bi-person-vcard', $mod),
            P::part('a_users_acct', 'Account actions', 'bi-key', P::ALL, [
                P::action('a_users_acct.reset', 'Reset password', P::ALL),
                P::action('a_users_acct.suspend', 'Suspend / reinstate account', P::ALL),
                P::action('a_users_acct.invite', 'Resend invite', P::ALL),
                P::action('a_users_acct.batch', 'Change batch', P::ALL),
            ]),
            P::part('a_users_learning', 'Student learning', 'bi-play-circle', $staff, [
                P::action('a_users_learning.enroll', 'Enroll / remove courses', P::ALL),
            ]),
            P::part('a_users_attend', 'Student attendance', 'bi-calendar-check', $staff),
            P::part('a_users_certs', 'Student certificates', 'bi-award', $staff),
            P::part('a_users_logs', 'Activity logs', 'bi-list-check', $mod),
        ],
    ],
];
