<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Exceptions\MobileApiException;
use App\Models\Batch;
use App\Models\College;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CollegeService;
use App\Services\PermissionTree;
use App\Services\SpecialistService;
use App\Services\UserService;
use App\Support\SafeHtml;
use App\Support\StudentScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Section 9: user management. Who may do what mirrors UserPolicy and the web routes. */
class UserController extends MobileAppController
{
    /** Roles that carry a public profile (specialists, short description, biography). */
    private const PROFILE_ROLES = [Role::Ob, Role::Mentor, Role::Member, Role::Institution];

    /** Roles that belong to a batch. */
    private const BATCH_ROLES = [Role::Student, Role::Mentor, Role::Trainer];

    public function __construct(
        private readonly UserService $users,
        private readonly CollegeService $colleges,
        private readonly PermissionTree $tree,
        private readonly SpecialistService $specialists,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $q = $this->validate($request, [
                'role' => ['nullable', Rule::in([...Role::values(), 'all'])],
                'status' => ['nullable', Rule::in(['active', 'suspended', 'invited', 'all'])],
                'institute' => ['nullable', 'integer', 'min:1'],
                'batch' => ['nullable', 'integer', 'min:1'],
            ], ['role.in' => 'Unknown role.', 'status.in' => 'Unknown status.']);

            $perms = $this->tree->forRole($actor->role->value);
            $all = $this->visible($actor)->latest('id')->get();

            $rows = $all
                ->when($this->filterValue($request, 'role'), fn ($c, $v) => $c->filter(fn (User $u) => $u->role->value === $v))
                ->when($this->filterValue($request, 'status'), fn ($c, $v) => $c->filter(fn (User $u) => $this->statusKey($u) === $v))
                ->when($this->filterValue($request, 'institute'), fn ($c, $v) => $c->filter(fn (User $u) => (string) $u->college_id === $v))
                ->when($this->filterValue($request, 'batch'), fn ($c, $v) => $c->filter(fn (User $u) => (string) $u->batch_id === $v))
                ->map(fn (User $u) => $this->item($u, $this->actions($actor, $u, $perms)));

            $institute = $q['institute'] ?? null;
            $roleOptions = collect(Role::cases())->reject(fn (Role $r) => $r === Role::SuperAdmin && ! Role::seesSuperAdmin($actor))
                ->mapWithKeys(fn (Role $r) => [$r->value => [$this->roleLabel($r), $all->where('role', $r)->count()]])->all();

            return $this->listResponse(
                $request, $rows, ['name', 'username', 'code', 'email', 'mobile'],
                [
                    $this->stat('total', 'Total users', $all->count(), 'users', 'blue'),
                    $this->stat('active', 'Active', $all->filter(fn (User $u) => $this->statusKey($u) === 'active')->count(), 'check', 'green'),
                    $this->stat('suspended', 'Suspended', $all->filter(fn (User $u) => $this->statusKey($u) === 'suspended')->count(), 'pause', 'red'),
                    $this->stat('invited', 'Invited', $all->filter(fn (User $u) => $this->statusKey($u) === 'invited')->count(), 'mail', 'amber'),
                ],
                [
                    $this->filter('role', 'Role', $roleOptions, 'All roles', 'role', 'select', $this->filterValue($request, 'role')),
                    $this->filter('status', 'Status', ['active' => 'Active', 'suspended' => 'Suspended', 'invited' => 'Invited'], 'All status', 'filter', 'select', $this->filterValue($request, 'status')),
                    $this->filter('institute', 'Institute', $this->instituteOptions($actor), 'All institutes', 'institute', 'select', $this->filterValue($request, 'institute')),
                    $this->filter('batch', 'Batch', $this->batchOptions($institute ? (int) $institute : null), 'All batches', 'batch', 'select', $this->filterValue($request, 'batch')),
                ],
                [],
                ['create' => $this->manageableRoles($actor) !== [], 'export' => in_array('a_users_list.export', $perms['actions'], true)],
            );
        });
    }

    public function form(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $q = $this->validate($request, [
                'id' => ['nullable', 'integer', 'min:1'],
                'institute' => ['nullable', 'integer', 'min:1'],
                'role' => ['nullable', Rule::enum(Role::class)],
            ]);

            $target = isset($q['id']) ? $this->findVisible($actor, (int) $q['id']) : null;
            if ($target) {
                $this->authorizeManage($actor, $target);
            } elseif ($this->manageableRoles($actor) === []) {
                throw MobileApiException::forbidden('You do not have permission to create accounts.');
            }

            $roles = $target ? [$target->role] : $this->manageableRoles($actor);
            $role = $target?->role ?? (isset($q['role']) ? Role::from($q['role']) : null);
            $institute = $q['institute'] ?? $target?->college_id;
            $profile = ['role' => array_map(fn (Role $r) => $r->value, self::PROFILE_ROLES)];

            $fields = [
                $this->field('role', 'Role', 'select', true, 'Choose a role', array_map(fn (Role $r) => ['value' => $r->value, 'label' => $this->roleLabel($r)], $roles)),
                $this->field('institute_id', 'Institute', 'select', true, 'Choose an institute', $this->options($this->instituteOptions($actor)), ['role' => $this->values(fn (Role $r) => $r->requiresCollege())]),
                $this->field('batch', 'Batch', 'select', false, 'Choose a batch', $this->options($this->batchOptions($institute ? (int) $institute : null)), ['role' => $this->values(fn (Role $r) => in_array($r, self::BATCH_ROLES, true))]),
                $this->field('name', 'Full name', 'text', true, null, null, null, ['min' => 2, 'max' => 150, 'pattern' => null]),
                $this->field('username', 'Username', 'text', false, 'Leave empty to generate one', null, null, ['min' => 3, 'max' => 60, 'pattern' => '^[a-z0-9._-]+$']),
                $this->field('password', 'Password', 'password', false, $target ? 'Leave empty to keep the current one' : 'Leave empty to generate one', null, null, ['min' => 6, 'max' => 100, 'pattern' => null]),
                $this->field('mobile', 'Mobile', 'phone', false, null, null, null, ['min' => null, 'max' => 20, 'pattern' => null]),
                $this->field('email', 'Email', 'email', false, null, null, null, ['min' => null, 'max' => 150, 'pattern' => null]),
                $this->field('specialists', 'Specialists', 'multiselect', false, 'Add specialists', $this->options(array_combine($this->specialists->names(), $this->specialists->names()) ?: []), $profile),
                $this->field('short_description', 'Short description', 'text', false, null, null, $profile, ['min' => null, 'max' => 255, 'pattern' => null]),
                $this->field('biography', 'Biography', 'textarea', false, null, null, $profile, ['min' => null, 'max' => 5000, 'pattern' => null]),
            ];

            return $this->success([
                'fields' => $fields,
                'values' => [
                    'role' => $role?->value,
                    'institute_id' => $institute ? (string) $institute : null,
                    'batch' => $target?->batch_id ? (string) $target->batch_id : null,
                    'name' => $target?->name ?? '',
                    'username' => $target?->username ?? '',
                    'password' => '',
                    'mobile' => $target?->mobile ?? '',
                    'email' => $target?->email ?? '',
                    'specialists' => $target ? $this->specialistList($target) : [],
                    'short_description' => $target?->short_description ?? '',
                    'biography' => $target?->biography ?? '',
                ],
            ]);
        });
    }

    public function store(Request $request, string $role_id): JsonResponse
    {
        return $this->write(function () use ($request) {
            $actor = $this->actor($request);
            $this->normalize($request);
            $this->authorizeCreate($actor, Role::tryFrom((string) $request->input('role')));

            $data = $this->validate($request, [
                'role' => ['required', Rule::enum(Role::class)],
                'institute_id' => [Rule::requiredIf(fn () => Role::tryFrom((string) $request->input('role'))?->requiresCollege() ?? false), 'nullable', 'integer', Rule::exists('colleges', 'id')],
                'batch' => ['nullable', 'integer', Rule::exists('batches', 'id')],
                'name' => ['required', 'string', 'min:2', 'max:150'],
                'username' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
                'password' => ['nullable', 'string', 'min:6', 'max:100'],
                'mobile' => ['nullable', 'string', 'max:20'],
                'email' => ['nullable', 'email', 'max:150', Rule::unique('users', 'email')],
                'specialists' => ['nullable', 'array', 'max:20'],
                'specialists.*' => ['string', 'max:80'],
                'short_description' => ['nullable', 'string', 'max:255'],
                'biography' => ['nullable', 'string', 'max:5000'],
            ], $this->messages());

            $role = Role::from($data['role']);
            $this->authorizeCreate($actor, $role);
            $batchId = in_array($role, self::BATCH_ROLES, true) ? ($data['batch'] ?? null) : null;
            $this->assertBatchFits($batchId, $role->requiresCollege() ? ($data['institute_id'] ?? null) : null);

            [$user, $temp] = $this->users->create($actor, $role, [
                'name' => $data['name'],
                'username' => $data['username'] ?? null,
                'temp_password' => $data['password'] ?? null,
                'college_id' => $data['institute_id'] ?? null,
                'batch_id' => $batchId,
                'mobile' => $data['mobile'] ?? null,
                'email' => $data['email'] ?? null,
            ]);

            if (in_array($role, self::PROFILE_ROLES, true)) {
                $specialist = SpecialistService::normalize(implode(', ', $data['specialists'] ?? []));
                $this->specialists->remember($specialist);
                $user->update([
                    'specialist' => $specialist,
                    'short_description' => $data['short_description'] ?? null,
                    'biography' => SafeHtml::clean($data['biography'] ?? null),
                ]);
            }

            return $this->created(
                ['item' => $this->item($this->reload($user), $this->actions($actor, $user, $this->tree->forRole($actor->role->value)))]
                + (empty($data['password']) ? ['temporary_password' => $temp] : []),
                'User created.',
            );
        });
    }

    public function show(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $actor = $this->actor($request);
            $user = $this->findVisible($actor, (int) $id);
            $perms = $this->tree->forRole($actor->role->value);
            $actions = $this->actions($actor, $user, $perms);

            $tabs = [];
            if ($user->role === Role::Student) {
                $own = $actor->is($user);
                foreach (['learning' => ['Learning', 'a_users_learning'], 'attendance' => ['Attendance', 'a_users_attend'], 'certificates' => ['Certificates', 'a_users_certs']] as $key => [$label, $slug]) {
                    if ($own || in_array($slug, $perms['modules'], true)) {
                        $tabs[] = ['key' => $key, 'label' => $label];
                    }
                }
            }

            return $this->success([
                'item' => $this->item($user, $actions),
                'tabs' => $tabs,
                'qr' => $user->role === Role::Student ? $this->qr($user) : null,
                'actions' => $actions,
            ]);
        });
    }

    public function update(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $target = $this->findVisible($actor, (int) $id);
            $this->authorizeManage($actor, $target);

            $this->normalize($request);
            $request->mergeIfMissing([
                'name' => $target->name,
                'username' => $target->username,
                'institute_id' => $target->college_id,
                'batch' => $target->batch_id,
                'mobile' => $target->mobile,
                'email' => $target->email,
                'specialists' => $this->specialistList($target),
                'short_description' => $target->short_description,
                'biography' => $target->biography,
            ]);

            $data = $this->validate($request, [
                'role' => ['nullable', Rule::enum(Role::class)],
                'institute_id' => [Rule::requiredIf($target->role->requiresCollege()), 'nullable', 'integer', Rule::exists('colleges', 'id')],
                'batch' => ['nullable', 'integer', Rule::exists('batches', 'id')],
                'name' => ['required', 'string', 'min:2', 'max:150'],
                'username' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')->ignore($target->id)],
                'password' => ['nullable', 'string', 'min:6', 'max:100'],
                'mobile' => ['nullable', 'string', 'max:20'],
                'email' => ['nullable', 'email', 'max:150', Rule::unique('users', 'email')->ignore($target->id)],
                'specialists' => ['nullable', 'array', 'max:20'],
                'specialists.*' => ['string', 'max:80'],
                'short_description' => ['nullable', 'string', 'max:255'],
                'biography' => ['nullable', 'string', 'max:5000'],
            ], $this->messages());

            if (isset($data['role']) && $data['role'] !== $target->role->value) {
                throw MobileApiException::invalid('role', 'The role of an account cannot be changed.');
            }
            $batchId = in_array($target->role, self::BATCH_ROLES, true) ? ($data['batch'] ?? null) : null;
            $this->assertBatchFits($batchId, $target->role->requiresCollege() ? ($data['institute_id'] ?? null) : null);

            $profile = in_array($target->role, self::PROFILE_ROLES, true);
            $user = $this->users->update($actor, $target, [
                'name' => $data['name'],
                'username' => $data['username'],
                'college_id' => $data['institute_id'] ?? null,
                'batch_id' => $batchId,
                'mobile' => $data['mobile'] ?? null,
                'email' => $data['email'] ?? null,
                'specialist' => $profile ? SpecialistService::normalize(implode(', ', $data['specialists'] ?? [])) : $target->specialist,
                'short_description' => $profile ? ($data['short_description'] ?? null) : $target->short_description,
                'biography' => $profile ? SafeHtml::clean($data['biography'] ?? null) : $target->biography,
            ]);

            if (! empty($data['password'])) {
                $user->update(['password' => $data['password'], 'must_change_password' => true]);
                $user->tokens()->delete();
                $this->audit->record($actor, 'Changed the password of '.$user->name, $user->public_id);
            }

            return $this->updated(['item' => $this->item($this->reload($user), $this->actions($actor, $user, $this->tree->forRole($actor->role->value)))], 'User updated.');
        });
    }

    public function status(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $target = $this->findVisible($actor, (int) $id);
            $this->authorizeManage($actor, $target);
            $this->authorizeSlug($actor, 'a_users_acct.suspend');

            $data = $this->validate($request, ['status' => ['required', Rule::in(['active', 'suspended'])]], ['status.in' => 'Status must be active or suspended.']);
            if ($actor->is($target)) {
                throw MobileApiException::conflict('You cannot change the status of your own account.');
            }

            $data['status'] === 'suspended' ? $this->users->suspend($actor, $target) : $this->users->activate($actor, $target);

            return $this->success(
                ['item' => $this->item($this->reload($target), $this->actions($actor, $target, $this->tree->forRole($actor->role->value)))],
                $data['status'] === 'suspended' ? 'Account suspended.' : 'Account reactivated.',
            );
        });
    }

    public function resetPassword(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $target = $this->findVisible($actor, (int) $id);
            $this->authorizeManage($actor, $target);
            $this->authorizeSlug($actor, 'a_users_acct.reset');

            $temp = $this->users->resetPassword($actor, $target);

            return $this->success(['temporary_password' => $temp, 'sent_to' => $target->email ?? $target->mobile], 'Temporary password created.');
        });
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $target = $this->findVisible($actor, (int) $id);
            $this->authorizeManage($actor, $target);

            if ($actor->is($target)) {
                throw MobileApiException::conflict('You cannot delete your own account.');
            }
            if ($target->attendance()->exists()) {
                throw MobileApiException::conflict("{$target->name} has attendance records. Suspend the account instead.");
            }

            $this->users->delete($actor, $target);

            return $this->deleted($target->id, "{$target->name} has been deleted.");
        });
    }

    // ---- scope and permissions ----------------------------------------------------------------------------------

    /** The accounts the caller may see: the web user list's rule, plus students and trainers see only themselves. */
    private function visible(User $actor): Builder
    {
        return User::query()
            ->with(['college:id,name', 'batch:id,name'])
            ->when(! Role::seesSuperAdmin($actor), fn ($q) => $q->where('role', '!=', Role::SuperAdmin->value))
            ->when(in_array($actor->role, [Role::Student, Role::Trainer], true), fn ($q) => $q->where('id', $actor->id))
            ->when($actor->role === Role::Mentor, fn ($q) => $q->where(fn ($w) => $w
                ->where('id', $actor->id)
                ->orWhere(fn ($s) => $s->where('role', Role::Student->value)->whereIn('batch_id', StudentScope::batchIds($actor)))
                ->orWhere(fn ($m) => $m->where('role', Role::Mentor->value)->whereIn('name', $this->mentorNames(StudentScope::courseIds($actor))))))
            ->when($actor->role === Role::Institution, fn ($q) => $q->where(fn ($w) => $w
                ->where('id', $actor->id)
                ->orWhere(fn ($s) => $s->where('role', Role::Student->value)->where('college_id', $actor->college_id ?? 0))
                ->orWhere(fn ($m) => $m->where('role', Role::Mentor->value)->whereIn('name', StudentScope::collegeMentorNames($actor)))));
    }

    /** Names of the mentors listed on the given courses. */
    private function mentorNames(\Illuminate\Database\Query\Builder $courseIds): array
    {
        return DB::table('courses')->whereIn('id', $courseIds)->pluck('mentors')
            ->flatMap(fn ($json) => (array) json_decode((string) $json, true))->filter()->unique()->values()->all();
    }

    private function findVisible(User $actor, int $id): User
    {
        $user = $this->visible($actor)->find($id);

        return $user ?? throw MobileApiException::notFound('User not found.');
    }

    /** @return list<Role> roles the caller may create and manage */
    private function manageableRoles(User $actor): array
    {
        return match ($actor->role) {
            Role::SuperAdmin => Role::cases(),
            Role::Admin => array_values(array_filter(Role::cases(), fn (Role $r) => $r !== Role::SuperAdmin)),
            Role::Ob => [Role::Student],
            default => [],
        };
    }

    private function authorizeCreate(User $actor, ?Role $role): void
    {
        $response = Gate::forUser($actor)->inspect('create', [User::class, $role]);
        if ($response->denied()) {
            throw MobileApiException::forbidden($response->message());
        }
    }

    private function authorizeManage(User $actor, User $target): void
    {
        $response = Gate::forUser($actor)->inspect('manage', $target);
        if ($response->denied()) {
            throw MobileApiException::forbidden($response->message());
        }
    }

    private function authorizeSlug(User $actor, string $slug): void
    {
        if (! $this->tree->allows($actor->role->value, $slug)) {
            throw MobileApiException::forbidden();
        }
    }

    /** @param array{actions: list<string>} $perms */
    private function actions(User $actor, User $target, array $perms): array
    {
        $actions = ['view'];
        if (! Gate::forUser($actor)->allows('manage', $target)) {
            return $actions;
        }
        $self = $actor->is($target);
        $actions[] = 'edit';
        if (! $self && in_array('a_users_acct.suspend', $perms['actions'], true)) {
            $actions[] = $target->isSuspended() ? 'activate' : 'suspend';
        }
        if (in_array('a_users_acct.reset', $perms['actions'], true)) {
            $actions[] = 'reset_password';
        }
        if (! $self) {
            $actions[] = 'delete';
        }

        return $actions;
    }

    /** A batch tied to specific institutes is only open to those institutes. */
    private function assertBatchFits(?int $batchId, ?int $instituteId): void
    {
        if ($batchId === null || $instituteId === null) {
            return;
        }
        $batch = Batch::query()->with('colleges:id')->findOrFail($batchId);
        if ($batch->colleges->isNotEmpty() && ! $batch->colleges->contains('id', $instituteId)) {
            throw MobileApiException::invalid('batch', 'That batch is not open to this institute.');
        }
    }

    // ---- shaping ------------------------------------------------------------------------------------------------

    /** The student's QR: one scan link per course. `text` is the first one (a student with no course has none). */
    private function qr(User $student): array
    {
        $items = \App\Support\CertificateLinks::forStudent($student);

        return ['text' => $items[0]['text'] ?? null, 'items' => $items];
    }

    private function item(User $u, array $actions): array
    {
        return [
            'id' => (string) $u->id,
            'code' => $u->public_id,
            'name' => $u->name,
            'username' => $u->username,
            'email' => $u->email,
            'mobile' => $u->mobile,
            'role' => $u->role->value,
            'role_label' => $this->roleLabel($u->role),
            'institute_id' => $u->college_id ? (string) $u->college_id : null,
            'institute' => $u->college?->name,
            'batch_id' => $u->batch_id ? (string) $u->batch_id : null,
            'batch' => $u->batch?->name,
            'status' => $this->statusKey($u),
            'status_label' => $u->status->value,
            'last_sign_in' => $u->last_login?->toIso8601String(),
            'specialists' => $this->specialistList($u),
            'short_description' => $u->short_description ?? '',
            'biography' => $u->biography ?? '',
            'has_profile' => in_array($u->role, self::PROFILE_ROLES, true),
            'actions' => $actions,
        ];
    }

    private function statusKey(User $u): string
    {
        return strtolower($u->status->value);
    }

    private function roleLabel(Role $role): string
    {
        return ucwords(str_replace('_', ' ', $role->value));
    }

    /** @return list<string> */
    private function specialistList(User $u): array
    {
        return $u->specialist ? array_map('trim', explode(',', $u->specialist)) : [];
    }

    private function reload(User $u): User
    {
        return $u->refresh()->load(['college:id,name', 'batch:id,name']);
    }

    /** @return array<string, string> institute id => name, limited to what the caller may see */
    private function instituteOptions(User $actor): array
    {
        return $this->colleges->list($actor)->mapWithKeys(fn (College $c) => [(string) $c->id => $c->name])->all();
    }

    /** @return array<string, string> batch id => name; with an institute, only its batches (and those open to every institute) */
    private function batchOptions(?int $institute): array
    {
        return Batch::query()
            ->when($institute, fn ($q) => $q->where(fn ($w) => $w->doesntHave('colleges')->orWhereHas('colleges', fn ($c) => $c->where('colleges.id', $institute))))
            ->orderByDesc('start_date')->pluck('name', 'id')->mapWithKeys(fn ($name, $id) => [(string) $id => $name])->all();
    }

    /** @param array<string, string> $map value => label */
    private function options(array $map): array
    {
        return array_map(fn ($value, $label) => ['value' => (string) $value, 'label' => $label], array_keys($map), $map);
    }

    /** @return list<string> keys of the roles that pass the test */
    private function values(callable $test): array
    {
        return array_values(array_map(fn (Role $r) => $r->value, array_filter(Role::cases(), $test)));
    }

    private function field(string $key, string $label, string $type, bool $required, ?string $placeholder, ?array $options = null, ?array $visibleWhen = null, ?array $validation = null): array
    {
        return [
            'key' => $key, 'label' => $label, 'type' => $type, 'required' => $required, 'placeholder' => $placeholder,
            'options' => $options, 'visible_when' => $visibleWhen, 'validation' => $validation,
        ];
    }

    /** Trim text, turn empty strings into null, lower-case the role and the username. */
    private function normalize(Request $request): void
    {
        $clean = fn ($v) => is_string($v) ? (trim($v) ?: null) : $v;
        $input = array_map($clean, $request->all());
        foreach (['role', 'username'] as $key) {
            if (isset($input[$key])) {
                $input[$key] = strtolower($input[$key]);
            }
        }
        $request->replace($input);
    }

    private function messages(): array
    {
        return [
            'role.enum' => 'Unknown role.',
            'name.required' => 'Full name is required.',
            'username.unique' => 'Already used.',
            'username.regex' => 'Use lower-case letters, numbers, dots, dashes and underscores only.',
            'email.unique' => 'Already used.',
            'password.min' => 'Password must be at least 6 characters.',
            'institute_id.required' => 'Choose an institute for this role.',
            'institute_id.exists' => 'Institute not found.',
            'batch.exists' => 'Batch not found.',
        ];
    }
}
