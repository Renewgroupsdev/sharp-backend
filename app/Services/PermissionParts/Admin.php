<?php
// Parts for Notification Management, Roles & Permissions, Logs Management and Reports. Defaults equal today's access.
use App\Services\PermissionTree as P;

// Logs and Reports are open to more roles than the staff pair; parts follow their module's roles.
$logRoles = ['super_admin', 'admin', 'mentor', 'member', 'institution'];
$reportRoles = ['super_admin', 'admin', 'ob', 'institution'];

return [
    'a_notif' => [
        'sub_modules' => [
            P::part('a_notif_rules', 'Automatic notification rules', 'bi-bell', P::ALL, [
                P::action('a_notif_rules.toggle', 'Enable / disable a rule', P::ALL),
                P::action('a_notif_rules.edit', 'Edit rule wording', P::ALL),
                P::action('a_notif_rules.reset', 'Reset rule to default wording', P::ALL),
            ]),
            P::part('a_notif_send', 'Send notification', 'bi-send', P::ALL, [
                P::action('a_notif_send.send', 'Send a message by hand', P::ALL),
            ]),
        ],
    ],
    // a_roles deliberately has no parts: Super Admin must never lose the Roles & Permissions screen.
    'a_logs' => [
        'sub_modules' => [
            P::part('a_logs_list', 'Activity log', 'bi-list-check', $logRoles, [
                P::action('a_logs_list.filter', 'Search & filter the log', $logRoles),
                P::action('a_logs_list.export', 'Download the log (CSV)', $logRoles),
            ]),
        ],
    ],
    'a_reports' => [
        'sub_modules' => [
            P::part('a_reports_overview', 'Summary tiles & charts', 'bi-bar-chart', $reportRoles),
            P::part('a_reports_download', 'Download reports', 'bi-download', $reportRoles, [
                P::action('a_reports_download.export', 'Download report CSV', $reportRoles),
            ]),
        ],
    ],
];
