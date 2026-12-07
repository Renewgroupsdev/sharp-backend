<?php

namespace App\Support;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * The mobile API as data: every registered /api/mobile route with its sample request. One source for the Postman collection
 * and the browser tester, so both always match routes/mobile_app.php. Add a sample here when a new write endpoint appears.
 */
final class MobileApiCatalog
{
    private const PREFIX = 'api/mobile/';

    /** Routes that are not part of the collection. */
    private const SKIP = ['collection', 'collection/routes', 'tester', 'health'];

    /** Folder names for the first path segment after {role_id}. */
    private const FOLDERS = [
        'auth' => '01 Auth', 'dashboard' => '02 Dashboard', 'profile' => '03 Profile', 'notifications' => '04 Notifications',
        'users' => '05 Users', 'institutes' => '06 Institutes', 'batches' => '07 Batches', 'attendance' => '08 Attendance',
        'certificates' => '09 Certificates', 'courses' => '10 Courses', 'course-categories' => '10 Courses',
        'assignments' => '11 Assignments', 'assessments' => '12 Assessments', 'assessment-groups' => '12 Assessments',
        'assessment-questions' => '12 Assessments', 'quizzes' => '13 Quizzes', 'quiz-groups' => '13 Quizzes', 'quiz-questions' => '13 Quizzes',
        'submissions' => '14 Submissions', 'gallery' => '15 Gallery', 'chat' => '16 Chat and community',
        'uploads' => '17 Shared', 'roles' => '17 Shared', 'permissions' => '17 Shared', 'access' => '17 Shared', 'files' => '17 Shared',
    ];

    /**
     * @return list<array{name: string, folder: string, method: string, path: string, params: array<string, string>, query: array<string, string>, body: ?array, multipart: ?array, auth: bool}>
     */
    public static function endpoints(): array
    {
        $out = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var LaravelRoute $route */
            $uri = $route->uri();
            // /api/mobile also holds the older mobile routes; only the app API controllers belong in the collection.
            if (! str_starts_with($uri, self::PREFIX) || ! str_contains($route->getActionName(), 'Controllers\\Api\\MobileApp')) {
                continue;
            }
            $path = Str::after($uri, self::PREFIX);
            if (in_array($path, self::SKIP, true) || str_starts_with($path, 'files/')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $sample = self::samples()["$method $path"] ?? [];
                $segments = explode('/', $path);
                $first = $segments[0] === '{role_id}' ? ($segments[1] ?? '') : $segments[0];
                preg_match_all('/\{(\w+)\}/', $path, $m);
                $out[] = [
                    'name' => "$method /".preg_replace('#^\{role_id\}/#', '', $path),
                    'folder' => self::FOLDERS[$first] ?? '99 Other',
                    'method' => $method,
                    'path' => $path,
                    'params' => collect($m[1])->mapWithKeys(fn (string $p) => [$p => $p === 'role_id' ? '{{role_id}}' : ($p === 'enum' ? 'roles' : '1')])->all(),
                    'query' => $sample['query'] ?? [],
                    'body' => $sample['body'] ?? null,
                    'multipart' => $sample['multipart'] ?? null,
                    'auth' => ! str_starts_with($path, 'auth/login'),
                ];
            }
        }
        usort($out, fn ($a, $b) => [$a['folder'], $a['path'], $a['method']] <=> [$b['folder'], $b['path'], $b['method']]);

        return $out;
    }

    /** @return array<string, array{query?: array, body?: array, multipart?: array}> keyed "METHOD path" */
    public static function samples(): array
    {
        $list = ['page' => '1', 'per_page' => '20', 'search' => ''];

        return [
            'POST auth/login' => ['body' => ['username' => 'superadmin', 'password' => 'password', 'device_name' => 'Postman']],
            'GET {role_id}/notifications' => ['query' => ['kind' => 'all', 'unread' => '0', 'page' => '1']],
            'GET {role_id}/users' => ['query' => $list + ['role' => 'all', 'status' => 'all', 'institute' => 'all', 'batch' => 'all']],
            'GET {role_id}/users/form' => ['query' => ['id' => '']],
            'POST {role_id}/users' => ['body' => [
                'role' => 'student', 'institute_id' => '1', 'batch' => '1', 'name' => 'Keerthana V', 'username' => 'keerthana',
                'password' => 'Secret@123', 'mobile' => '9876543210', 'email' => 'k@example.com',
            ]],
            'PUT {role_id}/users/{id}' => ['body' => ['role' => 'student', 'institute_id' => '1', 'batch' => '1', 'name' => 'Keerthana V', 'mobile' => '9876543210', 'email' => 'k@example.com']],
            'POST {role_id}/users/{id}/status' => ['body' => ['status' => 'suspended']],
            'GET {role_id}/users/{id}/attendance' => ['query' => ['from' => '2026-12-01', 'to' => '2026-12-31']],
            'GET {role_id}/institutes' => ['query' => $list + ['status' => 'all', 'city' => 'all']],
            'POST {role_id}/institutes' => ['body' => ['name' => 'ABC College', 'city' => 'Chennai', 'principal' => 'Dr. Rao', 'phone' => '9876543210', 'email' => 'abc@example.com', 'active' => true]],
            'PUT {role_id}/institutes/{id}' => ['body' => ['name' => 'ABC College', 'city' => 'Chennai', 'principal' => 'Dr. Rao', 'phone' => '9876543210', 'email' => 'abc@example.com', 'active' => true]],
            'GET {role_id}/batches' => ['query' => $list + ['status' => 'all', 'institute' => 'all', 'course' => 'all']],
            'POST {role_id}/batches' => ['body' => ['name' => 'SHARP Batch 04', 'start_date' => '2026-12-10', 'end_date' => '2027-03-10', 'seats' => 60, 'mentors' => 2, 'status' => 'upcoming', 'institute_ids' => [1], 'course_ids' => [1]]],
            'PUT {role_id}/batches/{id}' => ['body' => ['name' => 'SHARP Batch 04', 'start_date' => '2026-12-10', 'end_date' => '2027-03-10', 'seats' => 60, 'mentors' => 2, 'status' => 'upcoming', 'institute_ids' => [1], 'course_ids' => [1]]],
            'GET {role_id}/attendance/reports' => ['query' => $list + ['status' => 'all', 'batch' => 'all', 'college' => 'all', 'date' => '2026-12-03']],
            'POST {role_id}/attendance/reports/{id}/mark' => ['body' => ['status' => 'present', 'actor_id' => '1', 'remark' => 'Medical reason']],
            'POST {role_id}/attendance/reports/bulk-mark' => ['body' => ['ids' => ['1', '2'], 'status' => 'present', 'actor_id' => '1', 'remark' => '']],
            'GET {role_id}/attendance/unmarked' => ['query' => ['date' => '2026-12-03', 'batch' => '', 'college' => '', 'search' => '']],
            'POST {role_id}/attendance/manual' => ['body' => ['date' => '2026-12-03', 'student_ids' => ['5', '6'], 'status' => 'absent', 'actor_id' => '1', 'remark' => 'On official duty']],
            'GET {role_id}/certificates' => ['query' => $list + ['status' => 'all', 'course' => 'all']],
            'POST {role_id}/certificates/{id}/reject' => ['body' => ['reason' => 'Attendance below the minimum']],
            'POST {role_id}/certificates/{id}/cancel' => ['body' => ['reason' => 'Issued in error']],
            'POST {role_id}/certificates/{id}/review' => ['body' => ['decision' => 'returned', 'note' => 'Attendance proof is missing']],
            'GET {role_id}/courses' => ['query' => $list + ['status' => 'all', 'category' => 'all', 'deleted' => '0']],
            'GET {role_id}/courses/{id}/students' => ['query' => ['search' => '']],
            'GET {role_id}/assignments' => ['query' => $list + ['status' => 'all', 'course' => 'all']],
            'PUT {role_id}/assignments/{id}/settings' => ['body' => ['values' => [
                'time_per_question' => 1, 'question_review' => true, 'multiple_attempts' => true, 'show_explanation' => true,
                'see_score_report' => true, 'random_questions' => false, 'same_questions_page' => false, 'see_answer_sheets' => true,
                'show_total_correct' => true, 'answer_sheet' => 'correct',
            ]]],
            'GET {role_id}/assessments' => ['query' => $list + ['status' => 'all', 'course' => 'all']],
            'PUT {role_id}/assessments/{id}/settings' => ['body' => ['values' => ['time_per_question' => 1, 'pass_percent' => 60, 'multiple_attempts' => true, 'answer_sheet' => 'correct', 'group_ids' => [1]]]],
            'GET {role_id}/assessment-questions' => ['query' => ['group' => '', 'type' => '', 'search' => '']],
            'GET {role_id}/quizzes' => ['query' => $list + ['status' => 'all', 'course' => 'all']],
            'PUT {role_id}/quizzes/{id}/settings' => ['body' => ['values' => ['time_per_question' => 1, 'pass_percent' => 60, 'questions_per_student' => 0, 'multiple_attempts' => true, 'answer_sheet' => 'correct', 'group_ids' => [1]]]],
            'GET {role_id}/quiz-questions' => ['query' => ['group' => '', 'type' => '', 'search' => '']],
            'GET {role_id}/submissions/quizzes' => ['query' => ['search' => '', 'status' => 'all', 'range' => 'all']],
            'GET {role_id}/submissions/assessments' => ['query' => ['search' => '', 'status' => 'all', 'range' => 'all']],
            'GET {role_id}/submissions/assignments' => ['query' => ['search' => '', 'status' => 'all', 'assignment' => 'all', 'range' => 'all']],
            'POST {role_id}/submissions/attempts/{attempt_id}/answers/{answer_id}/mark' => ['body' => ['marks' => 4, 'feedback' => 'Good structure.']],
            'GET {role_id}/gallery/events' => ['query' => ['search' => '', 'type' => 'photo', 'event' => '']],
            'POST {role_id}/gallery/events' => ['multipart' => ['title' => 'Orientation day', 'event_name' => 'Orientation', 'date' => '2026-12-01', 'description' => '', 'files[]' => '@file']],
            'POST {role_id}/gallery/events/{id}/items' => ['multipart' => ['title' => '', 'files[]' => '@file']],
            'PUT {role_id}/gallery/events/{id}/items/{item_id}' => ['body' => ['title' => 'New title']],
            'GET {role_id}/chat/conversations' => ['query' => ['tab' => 'all', 'search' => '']],
            'POST {role_id}/chat/conversations' => ['body' => ['kind' => 'group', 'title' => 'Batch 03', 'member_ids' => ['5', '6']]],
            'GET {role_id}/chat/people' => ['query' => ['search' => '']],
            'GET {role_id}/chat/pinned' => ['query' => ['conversation_id' => '']],
            'PUT {role_id}/chat/conversations/{id}' => ['body' => ['title' => 'Batch 03 (renamed)']],
            'POST {role_id}/chat/conversations/{id}/members' => ['body' => ['user_ids' => ['5']]],
            'GET {role_id}/chat/conversations/{id}/messages' => ['query' => ['limit' => '30']],
            'POST {role_id}/chat/conversations/{id}/messages' => ['body' => ['type' => 'text', 'text' => 'Hello everyone']],
            'POST {role_id}/uploads' => ['multipart' => ['type' => 'image', 'file' => '@file']],
        ];
    }
}
