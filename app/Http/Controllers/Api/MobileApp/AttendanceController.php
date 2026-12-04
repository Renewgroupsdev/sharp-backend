<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\AttendanceChoice;
use App\Enums\AttendanceRequestStatus;
use App\Enums\AttendanceStatus;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Exceptions\MobileApiException;
use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\User;
use App\Services\AttendanceRequestService;
use App\Services\AttendanceService;
use App\Services\PermissionTree;
use App\Support\StudentScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Attendance (spec 13). "Reports" are the students' own Present / Absent reports, which a marker settles; "manual" marks
 * students that have no attendance for a day. Only attendance markers (super admin, admin, OB, mentor) use it, and only
 * for the actions their role holds in Roles & Permissions.
 */
class AttendanceController extends MobileAppController
{
    private const REASONS = ['Medical reason', 'GPS / network issue', 'On official duty', 'Forgot to report'];

    public function __construct(
        private readonly AttendanceRequestService $requests,
        private readonly AttendanceService $attendance,
        private readonly PermissionTree $tree,
    ) {}

    public function reports(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $this->allow($actor, 'a_attend_reports');
            $q = $this->validate($request, [
                'status' => ['nullable', Rule::in(['all', 'pending', 'present', 'absent'])],
                'batch' => ['nullable', 'regex:/^(all|\d+)$/'],
                'college' => ['nullable', 'regex:/^(all|\d+)$/'],
                'date' => ['nullable', 'date_format:Y-m-d'],
            ], [
                'status.in' => 'status must be pending, present or absent.',
                'date.date_format' => 'date must look like 2026-12-03.',
            ]);

            $rows = $this->requests->list($actor, ['date' => $q['date'] ?? null]);
            $colleges = User::query()->whereIn('id', $rows->pluck('student_id'))->pluck('college_id', 'id');
            $rows = $rows
                ->when($this->filterValue($request, 'batch'), fn (Collection $c, $v) => $c->filter(fn (AttendanceRequest $r) => (string) $r->student->batch_id === $v))
                ->when($this->filterValue($request, 'college'), fn (Collection $c, $v) => $c->filter(fn (AttendanceRequest $r) => (string) $colleges[$r->student_id] === $v));

            $canMark = $this->can($actor, 'a_attend_reports.mark');
            $status = $this->filterValue($request, 'status');
            $shown = $rows->when($status, fn (Collection $c, $v) => $c->filter(fn (AttendanceRequest $r) => $this->statusOf($r) === $v));

            $count = fn (string $s) => $rows->filter(fn (AttendanceRequest $r) => $this->statusOf($r) === $s)->count();
            $manualCount = $this->unmarkedQuery($actor, today()->toDateString())->count();

            return $this->listResponse(
                $request,
                $shown->map(fn (AttendanceRequest $r) => $this->reportItem($r, $canMark)),
                ['name', 'code'],
                [
                    $this->stat('total', 'Total', $rows->count(), 'list', 'blue'),
                    $this->stat('pending', 'Pending', $count('pending'), 'clock', 'amber'),
                    $this->stat('present', 'Present', $count('present'), 'check', 'green'),
                    $this->stat('absent', 'Absent', $count('absent'), 'close', 'red'),
                ],
                [
                    $this->filter('status', 'Status', ['pending' => ['Pending', $count('pending')], 'present' => ['Present', $count('present')], 'absent' => ['Absent', $count('absent')]], 'All status', 'filter', 'select', $status),
                    $this->filter('batch', 'Batch', $this->options($rows, fn (AttendanceRequest $r) => $r->student->batch_id, fn (AttendanceRequest $r) => $r->student->batch?->name), 'All batches', 'batch', 'select', $this->filterValue($request, 'batch')),
                    $this->filter('college', 'College', $this->options($rows, fn (AttendanceRequest $r) => $colleges[$r->student_id], fn (AttendanceRequest $r) => $r->student->org), 'All colleges', 'college', 'select', $this->filterValue($request, 'college')),
                    $this->filter('date', 'Date', [], 'All dates', 'calendar', 'date', $q['date'] ?? null),
                ],
                [$this->tab('reports', 'Reports', $count('pending')), $this->tab('manual', 'Mark manually', $manualCount)],
                ['bulk_mark' => $canMark],
            );
        });
    }

    public function bulkMark(Request $request, string $role_id): JsonResponse
    {
        return $this->write(function () use ($request) {
            $actor = $this->actor($request);
            $this->allow($actor, 'a_attend_reports.mark');
            $data = $this->validate($request, [
                'ids' => ['required', 'array', 'min:1', 'max:200'],
                'ids.*' => ['required', 'integer', 'distinct', 'exists:attendance_requests,id'],
                'status' => ['required', Rule::in(['present', 'absent'])],
                'actor_id' => ['nullable', 'regex:/^u?\d+$/'],
                'remark' => ['nullable', 'string', 'max:255'],
            ], [
                'ids.required' => 'Select at least one report.',
                'ids.*.exists' => 'One of the selected reports no longer exists.',
                'status.in' => 'status must be present or absent.',
                'actor_id.regex' => 'actor_id must be a user id.',
            ]);

            $marker = $this->marker($actor, $data['actor_id'] ?? null);
            $reports = AttendanceRequest::query()->with('student')->whereIn('id', $data['ids'])->get();
            $reports->each(fn (AttendanceRequest $r) => $this->guardStudent($actor, $r->student));

            $items = $reports->map(fn (AttendanceRequest $r) => $this->requests->mark($marker, $r, AttendanceChoice::from(ucfirst($data['status'])), $data['remark'] ?? null));

            return $this->success([
                'updated' => $items->count(),
                'items' => $items->map(fn (AttendanceRequest $r) => $this->reportItem($r, true))->values()->all(),
            ], "{$items->count()} reports marked {$data['status']}.");
        });
    }

    public function mark(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->allow($actor, 'a_attend_reports.mark');
            $data = $this->validate($request, [
                'status' => ['required', Rule::in(['present', 'absent'])],
                'actor_id' => ['nullable', 'regex:/^u?\d+$/'],
                'remark' => ['nullable', 'string', 'max:255'],
            ], [
                'status.in' => 'status must be present or absent.',
                'actor_id.regex' => 'actor_id must be a user id.',
            ]);

            $report = AttendanceRequest::query()->with('student')->findOrFail($id);
            $this->guardStudent($actor, $report->student);
            $marker = $this->marker($actor, $data['actor_id'] ?? null);

            $saved = $this->requests->mark($marker, $report, AttendanceChoice::from(ucfirst($data['status'])), $data['remark'] ?? null);

            return $this->success(['item' => $this->reportItem($saved, true)], "Marked {$data['status']}.");
        });
    }

    public function unmarked(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $this->allow($actor, 'a_attend_manual');
            $q = $this->validate($request, [
                'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
                'batch' => ['nullable', 'regex:/^(all|\d+)$/'],
                'college' => ['nullable', 'regex:/^(all|\d+)$/'],
            ], [
                'date.date_format' => 'date must look like 2026-12-03.',
                'date.before_or_equal' => 'Attendance cannot be marked for a future date.',
            ]);
            $date = $q['date'] ?? today()->toDateString();

            $all = $this->unmarkedQuery($actor, $date)->with('batch:id,name')->orderBy('name')->get();
            $rows = $all
                ->when($this->filterValue($request, 'batch'), fn (Collection $c, $v) => $c->filter(fn (User $s) => (string) $s->batch_id === $v))
                ->when($this->filterValue($request, 'college'), fn (Collection $c, $v) => $c->filter(fn (User $s) => (string) $s->college_id === $v));
            $canMark = $this->can($actor, 'a_attend_manual.mark');

            return $this->listResponse(
                $request,
                $rows->map(fn (User $s) => [
                    'id' => (string) $s->id,
                    'name' => $s->name,
                    'code' => $s->public_id,
                    'college' => $s->org,
                    'batch' => $s->batch?->name,
                    'actions' => $canMark ? ['mark_present', 'mark_absent'] : [],
                ]),
                ['name', 'code'],
                [$this->stat('total', 'Unmarked', $all->count(), 'users', 'amber')],
                [
                    $this->filter('batch', 'Batch', $this->options($all, fn (User $s) => $s->batch_id, fn (User $s) => $s->batch?->name), 'All batches', 'batch', 'select', $this->filterValue($request, 'batch')),
                    $this->filter('college', 'College', $this->options($all, fn (User $s) => $s->college_id, fn (User $s) => $s->org), 'All colleges', 'college', 'select', $this->filterValue($request, 'college')),
                    $this->filter('date', 'Date', [], 'Today', 'calendar', 'date', $date),
                ],
                [$this->tab('manual', 'Mark manually', $all->count())],
                ['mark' => $canMark, 'bulk_mark' => $this->can($actor, 'a_attend_manual.bulk')],
                ['date' => $date],
            );
        });
    }

    public function manual(Request $request, string $role_id): JsonResponse
    {
        return $this->write(function () use ($request) {
            $actor = $this->actor($request);
            $this->allow($actor, 'a_attend_manual.mark');
            $data = $this->validate($request, [
                'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'student_ids' => ['required', 'array', 'min:1', 'max:500'],
                'student_ids.*' => ['required', 'integer', 'distinct', Rule::exists('users', 'id')->where('role', Role::Student->value)],
                'status' => ['required', Rule::in(['present', 'absent'])],
                'actor_id' => ['nullable', 'regex:/^u?\d+$/'],
                'remark' => [Rule::requiredIf($request->input('status') === 'absent'), 'nullable', 'string', 'max:255'],
            ], [
                'date.before_or_equal' => 'Attendance cannot be marked for a future date.',
                'student_ids.required' => 'Select at least one student.',
                'student_ids.*.exists' => 'One of the selected students does not exist.',
                'status.in' => 'status must be present or absent.',
                'remark.required' => 'A remark is required when marking absent.',
                'actor_id.regex' => 'actor_id must be a user id.',
            ]);

            if (count($data['student_ids']) > 1) {
                $this->allow($actor, 'a_attend_manual.bulk');
            }
            $marker = $this->marker($actor, $data['actor_id'] ?? null);
            $students = User::students()->whereIn('id', $data['student_ids'])->get();
            $students->each(fn (User $s) => $this->guardStudent($actor, $s));

            $done = Attendance::query()->whereIn('student_id', $students->pluck('id'))->whereDate('att_date', $data['date'])->count();
            if ($done > 0) {
                throw MobileApiException::conflict($done === 1 ? 'One of these students is already marked for that day.' : "{$done} of these students are already marked for that day.");
            }

            $present = $data['status'] === 'present';
            $result = $this->attendance->markMany(
                $marker,
                $students->pluck('public_id')->all(),
                $present ? AttendanceStatus::Manual : AttendanceStatus::Absent,
                ($data['remark'] ?? null) ?: ($present ? "Marked present manually by {$marker->name}" : null),
                $data['date'],
            );

            return $this->success(['created' => $result['marked']], "{$result['marked']} students marked {$data['status']}.");
        });
    }

    public function actors(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $this->allow($actor, 'a_attend_reports');

            return $this->success([
                'items' => $this->actingChoices($actor)->map(fn (User $u) => [
                    'id' => (string) $u->id,
                    'name' => $u->name,
                    'role' => $this->roleLabel($u->role),
                    'label' => $u->name.' — '.$this->roleLabel($u->role),
                ])->values()->all(),
                'default_id' => (string) $actor->id,
            ]);
        });
    }

    public function reasons(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $this->allow($this->actor($request), 'a_attend_reports');

            return $this->success(['items' => self::REASONS]);
        });
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** Attendance markers who hold the slug (a module or an action) in Roles & Permissions. */
    private function can(User $user, string $slug): bool
    {
        return in_array($user->role, Role::attendanceMarkers(), true) && $this->tree->allows($user->role->value, $slug);
    }

    private function allow(User $user, string $slug): void
    {
        if (! $this->can($user, $slug)) {
            throw MobileApiException::forbidden();
        }
    }

    /** A mentor only works with the students of their own batches. */
    private function guardStudent(User $actor, User $student): void
    {
        if ($actor->role === Role::Mentor && ! StudentScope::ownsBatch($actor, $student->batch_id)) {
            throw MobileApiException::forbidden('You can only mark your assigned students.');
        }
    }

    /** Who the caller may mark as: staff any active marker, a mentor only themselves. */
    private function actingChoices(User $actor): Collection
    {
        if ($actor->role === Role::Mentor) {
            return collect([$actor]);
        }

        return User::query()
            ->whereIn('role', array_map(fn (Role $r) => $r->value, Role::attendanceMarkers()))
            ->where('status', UserStatus::Active->value)
            ->when(! Role::seesSuperAdmin($actor), fn (Builder $q) => $q->where('role', '<>', Role::SuperAdmin->value))
            ->orderBy('name')
            ->get(['id', 'name', 'role']);
    }

    private function marker(User $actor, ?string $actorId): User
    {
        if ($actorId === null || $actorId === '') {
            return $actor;
        }

        return $this->actingChoices($actor)->firstWhere('id', (int) ltrim($actorId, 'u'))
            ?? throw MobileApiException::forbidden('You cannot mark attendance as this user.');
    }

    /** Active students with no attendance row on the day, within the caller's own students. */
    private function unmarkedQuery(User $actor, string $date): Builder
    {
        return StudentScope::apply(User::students(), $actor, 'users.id')
            ->where('status', UserStatus::Active->value)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('attendance')->whereColumn('attendance.student_id', 'users.id')->whereDate('attendance.att_date', $date));
    }

    private function statusOf(AttendanceRequest $r): string
    {
        return $r->status === AttendanceRequestStatus::Pending ? 'pending' : strtolower($r->decision?->value ?? 'pending');
    }

    private function reportItem(AttendanceRequest $r, bool $canMark): array
    {
        return [
            'id' => (string) $r->id,
            'student_id' => (string) $r->student_id,
            'name' => $r->student->name,
            'code' => $r->student->public_id,
            'college' => $r->student->org,
            'batch' => $r->student->batch?->name,
            'date' => $r->att_date->toDateString(),
            'reported' => strtolower($r->requested_status->value),
            'status' => $this->statusOf($r),
            'marked_by' => $r->resolver?->name,
            'remark' => $r->resolution_note ?? $r->reason,
            'actions' => $canMark ? ['mark_present', 'mark_absent'] : [],
        ];
    }

    /**
     * Filter options (id => [label, count]) from the rows' own values.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    private function options(Collection $rows, callable $id, callable $label): array
    {
        return $rows->filter(fn ($r) => $id($r) !== null)->groupBy($id)
            ->map(fn (Collection $g) => [(string) ($label($g->first()) ?? '—'), $g->count()])
            ->sortBy(fn (array $o) => $o[0])->all();
    }

    private function roleLabel(Role $role): string
    {
        return ucwords(str_replace('_', ' ', $role->value));
    }
}
