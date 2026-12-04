<?php

// Assignments, Assessments & Quiz (a_assess, under Course Management) and Quiz Attempts (a_attempts).
// Defaults reproduce today's behaviour. The older a_assess.create / edit / delete / grade / download and a_attempts.edit actions stay;
// the front end needs both the part action and the older one, so nothing is wider than before. Delete is held by nobody today, so it defaults to no role.
use App\Services\PermissionTree as P;

$staff = ['super_admin', 'admin', 'ob', 'mentor'];
$build = ['super_admin', 'admin', 'mentor'];

$kind = static fn (string $slug, string $name, string $icon, string $noun, array $extra = []) => P::part($slug, $name, $icon, $staff, [
    P::action("$slug.create", "Create $noun", $build),
    P::action("$slug.edit", "Edit $noun", $build),
    P::action("$slug.delete", "Delete $noun", []),
    ...$extra,
]);

return [
    'a_assess' => [
        'sub_modules' => [
            $kind('a_assess_assignment', 'Assignments', 'bi-journal-text', 'assignments', [
                P::action('a_assess_assignment.attachment', 'Upload / replace assignment document', $build),
            ]),
            $kind('a_assess_assessment', 'Assessments', 'bi-patch-check', 'assessments'),
            $kind('a_assess_quiz', 'Quizzes', 'bi-question-circle', 'quizzes'),
            P::part('a_assess_groups', 'Question / assessment groups', 'bi-collection', $staff, [
                P::action('a_assess_groups.create', 'Add group', $build),
                P::action('a_assess_groups.edit', 'Edit group', $build),
                P::action('a_assess_groups.delete', 'Delete group', []),
            ]),
            P::part('a_assess_bank', 'Question / assessment bank', 'bi-patch-question', $staff, [
                P::action('a_assess_bank.create', 'Add question', $build),
                P::action('a_assess_bank.edit', 'Edit question', $build),
                P::action('a_assess_bank.delete', 'Delete question', []),
            ]),
            P::part('a_assess_setup', 'Quiz & assessment settings', 'bi-sliders', $staff, [
                P::action('a_assess_setup.save', 'Save setup', $staff),
            ]),
            P::part('a_assess_subs', 'Assignment submissions', 'bi-inbox', $staff, [
                P::action('a_assess_subs.review', 'Mark under review / return', ['mentor', 'ob']),
                P::action('a_assess_subs.grade', 'Award marks & feedback', ['mentor', 'ob']),
                P::action('a_assess_subs.download', 'Download submitted files', P::ALL),
                P::action('a_assess_subs.export', 'Export submissions list', $staff),
            ]),
            P::part('a_assess_report', 'Quiz report', 'bi-bar-chart', $staff, [
                P::action('a_assess_report.export', 'Export results', $staff),
            ]),
        ],
    ],
    'a_attempts' => [
        'sub_modules' => [
            P::part('a_attempts_list', 'Attempts list', 'bi-list-ul', $staff),
            P::part('a_attempts_marking', 'Mark long answers', 'bi-pencil-square', $staff, [
                P::action('a_attempts_marking.mark', 'Mark long answers', $staff),
            ]),
        ],
    ],
];
