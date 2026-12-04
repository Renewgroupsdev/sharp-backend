<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\CourseStatus;
use App\Enums\LessonHost;
use App\Enums\LessonPrivacy;
use App\Enums\Role;
use App\Exceptions\MobileApiException;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CourseService;
use App\Support\StudentScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Course management (spec 15). Everyone reads what the course service lets them see (learners only published courses, a
 * mentor or trainer their own, an institution its students' courses); staff approve, delete and restore.
 */
class CourseController extends MobileAppController
{
    public function __construct(
        private readonly CourseService $courses,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $q = $this->validate($request, [
                'status' => ['nullable', Rule::in(['all', ...$this->statusKeys()])],
                'category' => ['nullable', 'regex:/^(all|\d+)$/'],
                'deleted' => ['nullable', 'in:0,1'],
            ], ['status.in' => 'status must be draft, published or archived.', 'deleted.in' => 'deleted must be 0 or 1.']);

            $staff = $actor->hasRole(...Role::staff());
            $deleted = $staff && ($q['deleted'] ?? '0') === '1';
            $live = $this->scoped($actor, $this->courses->list($actor));
            $trashed = $staff ? $this->scoped($actor, $this->courses->list($actor, ['trashed' => true])) : collect();
            $base = $deleted ? $trashed : $live;

            $status = $this->filterValue($request, 'status');
            $category = $this->filterValue($request, 'category');
            $rows = $base
                ->when($status, fn (Collection $c, $v) => $c->filter(fn (Course $x) => $this->key($x) === $v))
                ->when($category, fn (Collection $c, $v) => $c->filter(fn (Course $x) => (string) $x->course_category_id === $v));
            $students = $this->studentCounts($rows->pluck('id')->all());
            $count = fn (string $s) => $base->filter(fn (Course $x) => $this->key($x) === $s)->count();

            return $this->listResponse(
                $request,
                $rows->map(fn (Course $x) => $this->item($actor, $x, $students[$x->id] ?? 0)),
                ['title', 'code', 'category'],
                [
                    $this->stat('total', 'Total', $base->count(), 'course', 'blue'),
                    $this->stat('published', 'Published', $count('published'), 'check', 'green'),
                    $this->stat('draft', 'Draft', $count('draft'), 'edit', 'amber'),
                    $this->stat('archived', 'Archived', $count('archived'), 'archive', 'gray'),
                ],
                [
                    $this->filter('status', 'Status', ['published' => ['Published', $count('published')], 'draft' => ['Draft', $count('draft')], 'archived' => ['Archived', $count('archived')]], 'All status', 'filter', 'select', $status),
                    $this->filter('category', 'Category', $base->filter(fn (Course $x) => $x->category)->groupBy('course_category_id')
                        ->map(fn (Collection $g) => [$g->first()->category->name, $g->count()])->sortBy(fn (array $o) => $o[0])->all(), 'All categories', 'tag', 'select', $category),
                ],
                array_values(array_filter([
                    $this->tab('courses', 'Courses', $live->count()),
                    $this->tab('categories', 'Categories', CourseCategory::query()->count()),
                    $staff ? $this->tab('deleted', 'Deleted', $trashed->count()) : null,
                ])),
                ['create' => false, 'edit' => false, 'delete' => $this->canDelete($actor), 'restore' => $this->canRestore($actor), 'export' => false],
            );
        });
    }

    public function show(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $actor = $this->actor($request);
            $course = $this->courses->load($this->find($actor, $id));
            $staff = $actor->hasRole(...Role::staff());

            $chapters = $course->chapters
                ->when(! $staff, fn (Collection $c) => $c->where('status', 'Published'))
                ->map(fn ($chapter) => [
                    'id' => (string) $chapter->id,
                    'title' => $chapter->name,
                    'lessons' => $chapter->lessons
                        ->when(! $staff, fn (Collection $l) => $l->filter(fn ($x) => $x->privacy !== LessonPrivacy::Private))
                        ->map(fn ($lesson) => [
                            'id' => (string) $lesson->id,
                            'title' => $lesson->name,
                            'type' => in_array($lesson->host, [LessonHost::YouTube, LessonHost::VideoUpload], true) ? 'video' : 'document',
                            'minutes' => $lesson->duration_minutes,
                        ])->values()->all(),
                ])->values()->all();

            return $this->success([
                'item' => $this->item($actor, $course, $this->studentCounts([$course->id])[$course->id] ?? 0) + [
                    'about' => $course->description,
                    'learn' => $this->lines($course->outcomes),
                    'requirements' => $this->lines($course->requirements),
                    'chapters' => $chapters,
                ],
                'actions' => $this->actions($actor, $course),
            ]);
        });
    }

    public function students(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $actor = $this->actor($request);
            if (! $actor->hasRole(Role::SuperAdmin, Role::Admin, Role::Ob, Role::Mentor, Role::Institution)) {
                throw MobileApiException::forbidden();
            }
            $this->validate($request, ['batch' => ['nullable', 'regex:/^(all|\d+)$/']]);
            $course = $this->find($actor, $id);
            if ($actor->role === Role::Mentor && ! StudentScope::courseIds($actor)->where('c.id', $course->id)->exists()) {
                throw MobileApiException::forbidden('You can only see the students of the courses you teach.');
            }

            $all = StudentScope::apply(User::students(), $actor, 'users.id')
                ->whereIn('users.id', $this->enrolled($course->id))
                ->with('batch:id,name')->orderBy('name')->get();
            $progress = DB::table('learning_progress')->where('course_id', $course->id)->pluck('progress', 'user_id');
            $batch = $this->filterValue($request, 'batch');
            $rows = $all->when($batch, fn (Collection $c, $v) => $c->filter(fn (User $s) => (string) $s->batch_id === $v));

            return $this->listResponse(
                $request,
                $rows->map(fn (User $s) => [
                    'id' => (string) $s->id,
                    'name' => $s->name,
                    'code' => $s->public_id,
                    'college' => $s->org,
                    'batch' => $s->batch?->name,
                    'progress' => (int) ($progress[$s->id] ?? 0),
                ]),
                ['name', 'code'],
                [$this->stat('total', 'Students', $all->count(), 'users', 'blue')],
                [$this->filter('batch', 'Batch', $all->filter(fn (User $s) => $s->batch)->groupBy('batch_id')
                    ->map(fn (Collection $g) => [$g->first()->batch->name, $g->count()])->sortBy(fn (array $o) => $o[0])->all(), 'All batches', 'batch', 'select', $batch)],
            );
        });
    }

    public function approve(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            if (! $this->canApprove($actor)) {
                throw MobileApiException::forbidden();
            }
            $course = $this->find($actor, $id);

            if ($course->trashed()) {
                throw MobileApiException::conflict('This course is deleted. Restore it first.');
            }
            if ($course->status !== CourseStatus::Draft) {
                throw MobileApiException::conflict($course->status === CourseStatus::Published ? 'This course is already published.' : 'Only a draft course can be approved.');
            }

            $course->update(['status' => CourseStatus::Published]);
            $this->audit->record($actor, 'Published course', $course->code(), $course->title);

            return $this->success(['item' => $this->itemOf($actor, $course)], 'Course approved and published.');
        });
    }

    public function restore(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            if (! $this->canRestore($actor)) {
                throw MobileApiException::forbidden();
            }
            $course = $this->find($actor, $id);

            if (! $course->trashed()) {
                throw MobileApiException::conflict('This course is not deleted.');
            }
            if (Course::query()->where('title', $course->title)->exists()) {
                throw MobileApiException::conflict('A live course with this title exists. Rename it first.');
            }

            $restored = $this->courses->restore($actor, $course);

            return $this->success(['item' => $this->itemOf($actor, $restored)], 'Course restored.');
        });
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            if (! $this->canDelete($actor)) {
                throw MobileApiException::forbidden();
            }
            $course = $this->find($actor, $id);

            if ($course->trashed()) {
                throw MobileApiException::conflict('This course is already deleted.');
            }

            $this->courses->trash($actor, $course);

            return $this->success([
                'id' => (string) $course->id,
                'deleted' => true,
                'item' => $this->itemOf($actor, $course->refresh()),
            ], "{$course->title} was moved to Deleted.", 'DELETED');
        });
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function statusKeys(): array
    {
        return array_map(fn (CourseStatus $s) => strtolower($s->value), CourseStatus::cases());
    }

    private function key(Course $c): string
    {
        return strtolower($c->status->value);
    }

    private function canApprove(User $user): bool
    {
        return $user->hasRole(...Role::staff());
    }

    private function canDelete(User $user): bool
    {
        return $user->hasRole(...Role::staff());
    }

    private function canRestore(User $user): bool
    {
        return $user->hasRole(...Role::staff());
    }

    /** A trainer only sees the courses that list them as a mentor. */
    private function scoped(User $actor, Collection $courses): Collection
    {
        return $actor->role === Role::Trainer
            ? $courses->filter(fn (Course $c) => in_array($actor->name, $c->mentors ?? [], true))->values()
            : $courses;
    }

    /** A course the caller may open (trashed ones only for staff); anything else is a 404. */
    private function find(User $actor, string $id): Course
    {
        $staff = $actor->hasRole(...Role::staff());
        $course = Course::query()->withTrashed()->findOrFail($id);
        if (! $staff && ($course->trashed() || $course->status !== CourseStatus::Published)) {
            throw MobileApiException::notFound('Course not found.');
        }

        return $course;
    }

    private function itemOf(User $actor, Course $course): array
    {
        $course = $this->courses->load($course);

        return $this->item($actor, $course, $this->studentCounts([$course->id])[$course->id] ?? 0);
    }

    /** @return list<string> */
    private function actions(User $actor, Course $c): array
    {
        if ($c->trashed()) {
            return array_values(array_filter(['view', $this->canRestore($actor) ? 'restore' : null]));
        }

        return array_values(array_filter([
            'view',
            $c->status === CourseStatus::Draft && $this->canApprove($actor) ? 'approve' : null,
            $this->canDelete($actor) ? 'delete' : null,
        ]));
    }

    private function item(User $actor, Course $c, int $students): array
    {
        return [
            'id' => (string) $c->id,
            'code' => $c->code(),
            'title' => $c->title,
            'category' => $c->category?->name,
            'mentors' => $c->mentors ?? [],
            'batches' => $c->batches->pluck('name')->values()->all(),
            'delivery' => $c->mode?->value,
            'level' => $c->level?->value,
            'duration_hours' => $c->hours,
            'scope' => $c->scope?->value,
            'status' => $this->key($c),
            'students' => $students,
            'thumbnail' => $c->thumbnail,
            'deleted_on' => $c->deleted_at?->toIso8601String(),
            'actions' => $this->actions($actor, $c),
        ];
    }

    /** @return list<string> */
    private function lines(?string $text): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $text))));
    }

    /** User ids enrolled in a course: students of its batches plus those added one by one. */
    private function enrolled(int $courseId): \Illuminate\Database\Query\Builder
    {
        return DB::table('batch_course as bc')->join('users as u', 'u.batch_id', '=', 'bc.batch_id')
            ->where('bc.course_id', $courseId)->where('u.role', Role::Student->value)->select('u.id')
            ->union(DB::table('student_course')->where('course_id', $courseId)->select('user_id as id'));
    }

    /**
     * Enrolled students per course id.
     *
     * @param  list<int>  $ids
     * @return Collection<int, int>
     */
    private function studentCounts(array $ids): Collection
    {
        $union = DB::table('batch_course as bc')->join('users as u', 'u.batch_id', '=', 'bc.batch_id')
            ->where('u.role', Role::Student->value)->whereIn('bc.course_id', $ids)->select('bc.course_id', 'u.id as user_id')
            ->union(DB::table('student_course')->whereIn('course_id', $ids)->select('course_id', 'user_id'));

        return DB::query()->fromSub($union, 'e')->groupBy('course_id')->selectRaw('course_id, COUNT(*) AS n')->pluck('n', 'course_id')->map(fn ($n) => (int) $n);
    }
}
