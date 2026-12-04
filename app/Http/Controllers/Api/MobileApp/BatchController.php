<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\BatchStatus;
use App\Enums\Role;
use App\Exceptions\MobileApiException;
use App\Models\Batch;
use App\Models\College;
use App\Models\Course;
use App\Models\User;
use App\Services\BatchService;
use App\Services\PermissionTree;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Section 12: batches. Staff write; other roles read what BatchService::list() scopes to them. */
class BatchController extends MobileAppController
{
    /** App status key => stored status. */
    private const STATUS = ['upcoming' => BatchStatus::Enrolling, 'in_progress' => BatchStatus::Running, 'closed' => BatchStatus::Closed];

    private const LABELS = ['upcoming' => 'Upcoming', 'in_progress' => 'In progress', 'closed' => 'Closed'];

    public function __construct(
        private readonly BatchService $batches,
        private readonly PermissionTree $tree,
    ) {}

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $this->authorizeView($actor);
            $this->validate($request, [
                'status' => ['nullable', Rule::in([...array_keys(self::STATUS), 'all'])],
                'institute' => ['nullable', 'integer', 'min:1'],
                'course' => ['nullable', 'integer', 'min:1'],
            ], ['status.in' => 'Status must be upcoming, in_progress or closed.']);

            $all = $this->batches->list($actor);
            $canWrite = $this->canWrite($actor);

            $rows = $all
                ->when($this->filterValue($request, 'status'), fn ($c, $v) => $c->filter(fn (Batch $b) => $this->statusKey($b) === $v))
                ->when($this->filterValue($request, 'institute'), fn ($c, $v) => $c->filter(fn (Batch $b) => $b->colleges->contains('id', (int) $v)))
                ->when($this->filterValue($request, 'course'), fn ($c, $v) => $c->filter(fn (Batch $b) => $b->courses->contains('id', (int) $v)))
                ->map(fn (Batch $b) => $this->item($b, $canWrite));

            $count = fn (string $key) => $all->filter(fn (Batch $b) => $this->statusKey($b) === $key)->count();

            return $this->listResponse(
                $request, $rows, ['name'],
                [
                    $this->stat('total', 'Batches', $all->count(), 'batch', 'blue'),
                    $this->stat('upcoming', 'Upcoming', $count('upcoming'), 'calendar', 'amber'),
                    $this->stat('in_progress', 'In progress', $count('in_progress'), 'play', 'green'),
                    $this->stat('closed', 'Closed', $count('closed'), 'check', 'gray'),
                ],
                [
                    $this->filter('status', 'Status', self::LABELS, 'All status', 'filter', 'select', $this->filterValue($request, 'status')),
                    $this->filter('institute', 'Institute', $all->flatMap->colleges->unique('id')->sortBy('name')->mapWithKeys(fn ($c) => [(string) $c->id => $c->name])->all(), 'All institutes', 'institute', 'select', $this->filterValue($request, 'institute')),
                    $this->filter('course', 'Course', $all->flatMap->courses->unique('id')->sortBy('title')->mapWithKeys(fn ($c) => [(string) $c->id => $c->title])->all(), 'All courses', 'course', 'select', $this->filterValue($request, 'course')),
                ],
                [],
                ['create' => $canWrite],
            );
        });
    }

    public function form(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $this->authorizeWrite($this->actor($request));
            $q = $this->validate($request, ['id' => ['nullable', 'integer', 'min:1']]);
            $batch = isset($q['id']) ? Batch::query()->with(['colleges:id', 'courses:id'])->findOrFail($q['id']) : null;

            $field = fn (string $key, string $label, string $type, bool $required, ?array $options = null, ?array $validation = null, array $extra = []) => [
                'key' => $key, 'label' => $label, 'type' => $type, 'required' => $required, 'placeholder' => null,
                'options' => $options, 'visible_when' => null, 'validation' => $validation,
            ] + $extra;
            $options = fn (iterable $map) => collect($map)->map(fn ($label, $value) => ['value' => (string) $value, 'label' => $label])->values()->all();

            return $this->success([
                'fields' => [
                    $field('name', 'Batch name', 'text', true, null, ['min' => 2, 'max' => 60, 'pattern' => null], ['suggested' => $this->suggestName()]),
                    $field('start_date', 'Start date', 'date', true),
                    $field('end_date', 'End date', 'date', true),
                    $field('seats', 'Seats', 'number', true, null, ['min' => 1, 'max' => 5000, 'pattern' => null]),
                    $field('mentors', 'Mentors', 'number', false, null, ['min' => 0, 'max' => 500, 'pattern' => null]),
                    $field('status', 'Status', 'select', false, $options(self::LABELS)),
                    $field('institute_ids', 'Institutes', 'multiselect', false, $options(College::query()->orderBy('name')->pluck('name', 'id'))),
                    $field('course_ids', 'Courses', 'multiselect', false, $options(Course::query()->orderBy('title')->pluck('title', 'id'))),
                ],
                'values' => [
                    'name' => $batch?->name ?? '',
                    'start_date' => $batch?->start_date?->toDateString(),
                    'end_date' => $batch?->end_date?->toDateString(),
                    'seats' => $batch?->seats ?? 60,
                    'mentors' => $batch?->mentors ?? 0,
                    'status' => $batch ? $this->statusKey($batch) : 'upcoming',
                    'institute_ids' => $batch ? $batch->colleges->map(fn ($c) => (string) $c->id)->all() : [],
                    'course_ids' => $batch ? $batch->courses->map(fn ($c) => (string) $c->id)->all() : [],
                ],
            ]);
        });
    }

    public function store(Request $request, string $role_id): JsonResponse
    {
        return $this->write(function () use ($request) {
            $actor = $this->actor($request);
            $this->authorizeWrite($actor);
            $data = $this->validate($request, $this->rules(), $this->messages());

            $batch = $this->batches->create($actor, $this->payload($data));

            return $this->created(['item' => $this->item($batch, true)], 'Batch created.');
        });
    }

    public function update(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->authorizeWrite($actor);
            $batch = Batch::query()->findOrFail((int) $id);
            $data = $this->validate($request, $this->rules($batch), $this->messages());

            $batch = $this->batches->update($actor, $batch, $this->payload($data));

            return $this->updated(['item' => $this->item($batch, true)], 'Batch updated.');
        });
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->authorizeWrite($actor);
            $batch = Batch::query()->findOrFail((int) $id);

            $students = $batch->students()->count();
            if ($students > 0) {
                throw MobileApiException::conflict("{$students} ".($students === 1 ? 'student is' : 'students are')." enrolled in {$batch->name}.");
            }
            $others = $batch->users()->count();
            if ($others > 0) {
                throw MobileApiException::conflict("{$others} ".($others === 1 ? 'user is' : 'users are')." still assigned to {$batch->name}. Move them first.");
            }

            $this->batches->delete($actor, $batch);

            return $this->deleted($batch->id, "{$batch->name} has been deleted.");
        });
    }

    // ---- access -------------------------------------------------------------------------------------------------

    private function canWrite(User $actor): bool
    {
        return $actor->hasRole(...Role::staff());
    }

    private function authorizeWrite(User $actor): void
    {
        if (! $this->canWrite($actor)) {
            throw MobileApiException::forbidden('Only the programme office can change batches.');
        }
    }

    /** Staff always; other roles when Roles & Permissions gives them "View batch details". */
    private function authorizeView(User $actor): void
    {
        if (! $this->canWrite($actor) && ! $this->tree->allows($actor->role->value, 'a_orgs_batch.open')) {
            throw MobileApiException::forbidden();
        }
    }

    // ---- shaping ------------------------------------------------------------------------------------------------

    private function rules(?Batch $batch = null): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:60', Rule::unique('batches', 'name')->ignore($batch?->id)],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after:start_date'],
            'seats' => ['required', 'integer', 'min:1', 'max:5000'],
            'mentors' => ['nullable', 'integer', 'min:0', 'max:500'],
            'status' => ['nullable', Rule::in(array_keys(self::STATUS))],
            'institute_ids' => ['nullable', 'array'],
            'institute_ids.*' => ['integer', 'distinct', Rule::exists('colleges', 'id')],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['integer', 'distinct', Rule::exists('courses', 'id')->whereNull('deleted_at')],
        ];
    }

    private function messages(): array
    {
        return [
            'name.required' => 'Batch name is required.',
            'name.unique' => 'A batch with that name already exists.',
            'start_date.date_format' => 'Start date must look like 2026-12-01.',
            'end_date.date_format' => 'End date must look like 2026-12-31.',
            'end_date.after' => 'End date must be after the start date.',
            'status.in' => 'Status must be upcoming, in_progress or closed.',
            'institute_ids.*.exists' => 'Institute not found.',
            'course_ids.*.exists' => 'Course not found.',
        ];
    }

    /** Spec field names to what BatchService expects. */
    private function payload(array $data): array
    {
        return [
            'name' => $data['name'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'seats' => $data['seats'],
            'mentors' => $data['mentors'] ?? 0,
            'status' => isset($data['status']) ? self::STATUS[$data['status']]->value : null,
        ] + (array_key_exists('institute_ids', $data) ? ['college_ids' => $data['institute_ids'] ?? []] : [])
            + (array_key_exists('course_ids', $data) ? ['course_ids' => $data['course_ids'] ?? []] : []);
    }

    /** "SHARP Batch 04" after the highest numbered batch. */
    private function suggestName(): string
    {
        $last = Batch::query()->pluck('name')
            ->map(fn (string $n) => preg_match('/(\d+)\s*$/', $n, $m) ? (int) $m[1] : 0)->max() ?? 0;

        return 'SHARP Batch '.str_pad((string) ($last + 1), 2, '0', STR_PAD_LEFT);
    }

    private function statusKey(Batch $b): string
    {
        return array_search($b->status, self::STATUS, true) ?: 'upcoming';
    }

    private function item(Batch $b, bool $canWrite): array
    {
        return [
            'id' => (string) $b->id,
            'name' => $b->name,
            'start_date' => $b->start_date?->toDateString(),
            'end_date' => $b->end_date?->toDateString(),
            'seats' => (int) $b->seats,
            'mentors' => (int) $b->mentors,
            'status' => $this->statusKey($b),
            'status_label' => self::LABELS[$this->statusKey($b)],
            'institute_ids' => $b->colleges->map(fn ($c) => (string) $c->id)->all(),
            'institutes' => $b->colleges->map(fn ($c) => ['id' => (string) $c->id, 'name' => $c->name])->all(),
            'course_ids' => $b->courses->map(fn ($c) => (string) $c->id)->all(),
            'courses' => $b->courses->map(fn ($c) => ['id' => (string) $c->id, 'name' => $c->title])->all(),
            'students' => (int) $b->students_count,
            'actions' => $canWrite ? ['edit', 'delete'] : [],
        ];
    }
}
