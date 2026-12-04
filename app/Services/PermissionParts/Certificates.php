<?php
// Certificate Management: the certificate list, templates, mentor review and each section of the certificate settings.
use App\Services\PermissionTree as P;

$viewers = ['super_admin', 'admin', 'mentor', 'institution', 'student'];

return [
    'a_certs' => [
        'sub_modules' => [
            P::part('a_certs_list', 'Certificate list', 'bi-award', $viewers, [
                P::action('a_certs_list.issue', 'Issue certificate', P::ALL),
                P::action('a_certs_list.reject', 'Reject certificate', P::ALL),
                P::action('a_certs_list.cancel', 'Cancel issued certificate', P::ALL),
                P::action('a_certs_list.download', 'Download certificate', $viewers),
            ]),
            P::part('a_certs_review', 'Mentor certificate review', 'bi-patch-check', ['super_admin', 'admin', 'mentor'], [
                P::action('a_certs_review.approve', 'Approve (recommend) certificate', ['super_admin', 'admin', 'mentor']),
                P::action('a_certs_review.return', 'Return certificate with a note', ['super_admin', 'admin', 'mentor']),
            ]),
            P::part('a_certs_tpl', 'Certificate templates', 'bi-palette', P::ALL, [
                P::action('a_certs_tpl.create', 'Create template', P::ALL),
                P::action('a_certs_tpl.edit', 'Edit template', P::ALL),
                P::action('a_certs_tpl.delete', 'Delete template', P::ALL),
            ]),
            P::part('a_certs_design', 'Settings: design & layout', 'bi-palette2', P::ALL, [
                P::action('a_certs_design.edit', 'Change layout & accent colour', P::ALL),
            ]),
            P::part('a_certs_wording', 'Settings: wording', 'bi-fonts', P::ALL, [
                P::action('a_certs_wording.edit', 'Change type, title & wording', P::ALL),
            ]),
            P::part('a_certs_logos', 'Settings: logos', 'bi-images', P::ALL, [
                P::action('a_certs_logos.edit', 'Change logos', P::ALL),
            ]),
            P::part('a_certs_sign', 'Settings: signature', 'bi-pen', P::ALL, [
                P::action('a_certs_sign.edit', 'Change signature name, designation & image', P::ALL),
            ]),
            P::part('a_certs_extras', 'Settings: photo & QR', 'bi-person-badge', P::ALL, [
                P::action('a_certs_extras.edit', 'Change student photo & verification QR', P::ALL),
            ]),
            P::part('a_certs_numbering', 'Settings: numbering & eligibility', 'bi-hash', P::ALL, [
                P::action('a_certs_numbering.prefix', 'Change number prefix', P::ALL),
                P::action('a_certs_numbering.eligibility', 'Change minimum attendance & score', P::ALL),
            ]),
        ],
    ],
];
