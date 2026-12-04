<?php
// Institute Management page: summary tiles, the institutes list and the batches list. Defaults match what each role could do before.
use App\Services\PermissionTree as P;

$view = ['super_admin', 'admin', 'member', 'institution'];

return [
    'a_orgs' => [
        'sub_modules' => [
            P::part('a_orgs_stats', 'Summary tiles', 'bi-bar-chart', $view),
            P::part('a_orgs_inst', 'Colleges / institutes list', 'bi-bank', $view, [
                P::action('a_orgs_inst.open', 'View institute details', $view),
                P::action('a_orgs_inst.add', 'Add institute', P::ALL),
                P::action('a_orgs_inst.change', 'Edit institute', P::ALL),
                P::action('a_orgs_inst.remove', 'Delete institute', P::ALL),
                P::action('a_orgs_inst.export', 'Export institute list', $view),
            ]),
            P::part('a_orgs_batch', 'Batch details list', 'bi-calendar-range', $view, [
                P::action('a_orgs_batch.open', 'View batch details', $view),
                P::action('a_orgs_batch.add', 'Add batch', P::ALL),
                P::action('a_orgs_batch.change', 'Edit batch', P::ALL),
                P::action('a_orgs_batch.remove', 'Delete batch', P::ALL),
                P::action('a_orgs_batch.export', 'Export batch list', $view),
            ]),
        ],
    ],
];
