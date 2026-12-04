<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\CertificateStatus;
use App\Enums\LearningStatus;
use App\Enums\Role;
use App\Exceptions\MobileApiException;
use App\Models\Certificate;
use App\Models\CourseChapter;
use App\Models\LessonProgress;
use App\Models\User;
use App\Services\CertificateService;
use App\Services\LearningService;
use App\Services\PermissionTree;
use App\Support\StudentScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Section 10: the tabs of a student's profile (learning, attendance, certificates). */
class UserProfileController extends MobileAppController
{
    public function __construct(
        private readonly LearningService $learning,
        private readonly CertificateService $certificates,
        private readonly PermissionTree $tree,
    ) {}

    public function learning(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $student = $this->student($this->actor($request), (int) $id, 'a_users_learning');

            $rows = $this->learning->list(['q' => $student->public_id])->where('user_id', $student->id)->values();
            $courseIds = $rows->pluck('course_id')->all();

            $done = LessonProgress::query()->where('user_id', $student->id)->whereNotNull('completed_at')->pluck('course_lesson_id')->flip();
            $modules = CourseChapter::query()->whereIn('course_id', $courseIds)->with('lessons:id,course_chapter_id')->get()->groupBy('course_id');

            $items = $rows->map(fn (object $r) => [
                'id' => (string) $r->course_id,
                'title' => $r->course,
                'status' => $this->learningStatus((int) $r->progress),
                'progress' => (int) $r->progress,
                'materials_completed' => (int) $r->materials,
                'last_accessed' => $r->last_accessed_at ? \Illuminate\Support\Carbon::parse($r->last_accessed_at)->toIso8601String() : null,
                'modules' => ($modules[$r->course_id] ?? collect())->map(fn (CourseChapter $m) => [
                    'id' => (string) $m->id,
                    'title' => $m->name,
                    'done' => $m->lessons->filter(fn ($l) => $done->has($l->id))->count(),
                    'total' => $m->lessons->count(),
                ])->values()->all(),
            ])->all();

            return $this->success([
                'items' => $items,
                'stats' => [
                    $this->stat('courses', 'Courses', count($items), 'course', 'blue'),
                    $this->stat('in_progress', 'In progress', $rows->filter(fn ($r) => $r->progress > 0 && $r->progress < 100)->count(), 'play', 'amber'),
                    $this->stat('completed', 'Completed', $rows->filter(fn ($r) => $r->progress >= 100)->count(), 'check', 'green'),
                ],
            ]);
        });
    }

    public function attendance(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $actor = $this->actor($request);
            $q = $this->validate($request, [
                'from' => ['nullable', 'date_format:Y-m-d'],
                'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            ], ['from.date_format' => 'From must be a date like 2026-12-01.', 'to.date_format' => 'To must be a date like 2026-12-31.', 'to.after_or_equal' => 'To must not be before from.']);

            $student = $this->student($actor, (int) $id, 'a_users_attend');
            $response = Gate::forUser($actor)->inspect('viewAttendance', $student);
            if ($response->denied()) {
                throw MobileApiException::forbidden($response->message());
            }

            $records = $student->attendance()->with('marker:id,name')
                ->when($q['from'] ?? null, fn ($w, $v) => $w->whereDate('att_date', '>=', $v))
                ->when($q['to'] ?? null, fn ($w, $v) => $w->whereDate('att_date', '<=', $v))
                ->orderByDesc('att_date')->get();

            $present = $records->filter(fn ($r) => $r->status->countsAsAttended())->count();

            return $this->success([
                'summary' => [
                    'days' => $records->count(),
                    'present' => $present,
                    'absent' => $records->count() - $present,
                    'percent' => $records->isEmpty() ? 0 : (int) round($present / $records->count() * 100),
                ],
                'items' => $records->map(fn ($r) => [
                    'date' => $r->att_date->toDateString(),
                    'status' => strtolower($r->status->value),
                    'marked_by' => $r->marker?->name,
                ])->all(),
            ]);
        });
    }

    public function certificates(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $actor = $this->actor($request);
            $student = $this->student($actor, (int) $id, 'a_users_certs');

            $certs = $this->certificates->forStudent($student);
            $progress = DB::table('learning_progress')->where('user_id', $student->id)->pluck('progress', 'course_id');
            $canDownload = $actor->is($student) || $this->tree->allows($actor->role->value, 'a_certs_list.download');
            $tokens = collect(app(\App\Services\CertificateQrService::class)->forStudent($student))->pluck('token', 'course_id');

            return $this->success(['items' => $certs->map(function (Certificate $c) use ($progress, $canDownload, $tokens) {
                $issued = $c->status === CertificateStatus::Issued;
                $metrics = $c->getAttribute('metrics') ?? [];
                $pct = (int) ($progress[$c->course_id] ?? 0);

                return [
                    'id' => (string) $c->id,
                    'course' => $c->course->title,
                    'score' => $issued ? $c->score : ($metrics['score'] ?? null),
                    'attendance' => $issued ? $c->attendance : ($metrics['attendance'] ?? null),
                    'course_status' => $this->learningStatus($pct),
                    'progress' => $pct,
                    'certificate_status' => strtolower($c->status->value),
                    'number' => $c->number,
                    'issued_on' => ($c->issue_date ?? $c->issued_at)?->toDateString(),
                    'qr_link' => isset($tokens[$c->course_id]) ? \App\Support\CertificateLinks::scan($tokens[$c->course_id]) : null,
                    'verify_link' => $c->number && $issued ? \App\Support\CertificateLinks::verify($c->number) : null,
                    'actions' => $issued && $canDownload ? ['download'] : [],
                ];
            })->values()->all()]);
        });
    }

    /** The student behind the profile, if the caller may open the given tab for them. */
    private function student(User $actor, int $id, string $module): User
    {
        $student = User::query()->find($id);
        if (! $student || $student->role !== Role::Student || ! StudentScope::allows($actor, $student)) {
            throw MobileApiException::notFound('Student not found.');
        }
        if (! $actor->is($student) && ! in_array($module, $this->tree->forRole($actor->role->value)['modules'], true)) {
            throw MobileApiException::forbidden();
        }

        return $student;
    }

    private function learningStatus(int $progress): string
    {
        return str_replace(' ', '_', strtolower(LearningStatus::fromProgress($progress)->value));
    }
}
