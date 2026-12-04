<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\CollegeStatus;
use App\Enums\Role;
use App\Exceptions\MobileApiException;
use App\Models\College;
use App\Models\User;
use App\Services\CollegeService;
use App\Services\PermissionTree;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Section 11: institutes (colleges). Staff write, an institution reads only its own. */
class InstituteController extends MobileAppController
{
    public function __construct(
        private readonly CollegeService $colleges,
        private readonly PermissionTree $tree,
    ) {}

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $this->authorizeView($actor);
            $this->validate($request, [
                'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
                'city' => ['nullable', 'string', 'max:100'],
            ], ['status.in' => 'Status must be active or inactive.']);

            $all = $this->colleges->list($actor);
            $canWrite = $this->canWrite($actor);

            $rows = $all
                ->when($this->filterValue($request, 'status'), fn ($c, $v) => $c->filter(fn (College $x) => $this->statusKey($x) === $v))
                ->when($this->filterValue($request, 'city'), fn ($c, $v) => $c->filter(fn (College $x) => $x->city === $v))
                ->map(fn (College $c) => $this->item($c, $canWrite));

            $cities = $all->pluck('city')->filter()->unique()->sort()->mapWithKeys(fn ($city) => [$city => $city])->all();

            return $this->listResponse(
                $request, $rows, ['name', 'code', 'city', 'principal'],
                [
                    $this->stat('total', 'Institutes', $all->count(), 'institute', 'blue'),
                    $this->stat('active', 'Active', $all->filter(fn (College $c) => $this->statusKey($c) === 'active')->count(), 'check', 'green'),
                    $this->stat('inactive', 'Inactive', $all->filter(fn (College $c) => $this->statusKey($c) === 'inactive')->count(), 'pause', 'red'),
                    $this->stat('students', 'Students', (int) $all->sum('students_count'), 'users', 'purple'),
                ],
                [
                    $this->filter('status', 'Status', ['active' => 'Active', 'inactive' => 'Inactive'], 'All status', 'filter', 'select', $this->filterValue($request, 'status')),
                    $this->filter('city', 'City', $cities, 'All cities', 'location', 'select', $this->filterValue($request, 'city')),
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
            $college = isset($q['id']) ? College::query()->findOrFail($q['id']) : null;

            $text = fn (string $key, string $label, string $type, bool $required, int $max) => [
                'key' => $key, 'label' => $label, 'type' => $type, 'required' => $required, 'placeholder' => null,
                'options' => null, 'visible_when' => null, 'validation' => ['min' => null, 'max' => $max, 'pattern' => null],
            ];

            return $this->success([
                'fields' => [
                    $text('name', 'Institute name', 'text', true, 150),
                    $text('city', 'City', 'text', false, 100),
                    $text('principal', 'Principal', 'text', false, 150),
                    $text('phone', 'Phone', 'phone', false, 20),
                    $text('email', 'Email', 'email', false, 150),
                    ['key' => 'active', 'label' => 'Active', 'type' => 'switch', 'required' => false, 'placeholder' => null, 'options' => null, 'visible_when' => null, 'validation' => null],
                ],
                'values' => [
                    'name' => $college?->name ?? '',
                    'city' => $college?->city ?? '',
                    'principal' => $college?->principal_name ?? '',
                    'phone' => $college?->mobile ?? '',
                    'email' => $college?->email ?? '',
                    'active' => $college ? $college->status === CollegeStatus::Active : true,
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

            $college = $this->colleges->create($actor, $this->payload($data));
            if (($data['active'] ?? true) === false) {
                $college = $this->colleges->update($actor, $college, ['name' => $college->name, 'status' => CollegeStatus::Inactive->value]);
            }

            return $this->created(['item' => $this->item($this->fresh($college), true)], 'Institute created.');
        });
    }

    public function update(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->authorizeWrite($actor);
            $college = College::query()->findOrFail((int) $id);
            $data = $this->validate($request, $this->rules($college), $this->messages());

            $payload = $this->payload($data);
            if (array_key_exists('active', $data)) {
                $payload['status'] = $data['active'] ? CollegeStatus::Active->value : CollegeStatus::Inactive->value;
            }
            $college = $this->colleges->update($actor, $college, $payload);

            return $this->updated(['item' => $this->item($this->fresh($college), true)], 'Institute updated.');
        });
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->authorizeWrite($actor);
            $college = College::query()->findOrFail((int) $id);

            $students = $college->students()->count();
            if ($students > 0) {
                throw MobileApiException::conflict("This institute still has {$students} ".($students === 1 ? 'student.' : 'students.'));
            }

            $this->colleges->delete($actor, $college);

            return $this->deleted($college->id, "{$college->name} has been deleted.");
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
            throw MobileApiException::forbidden('Only the programme office can change institutes.');
        }
    }

    /** Staff always; other roles when Roles & Permissions gives them "View institute details". */
    private function authorizeView(User $actor): void
    {
        if (! $this->canWrite($actor) && ! $this->tree->allows($actor->role->value, 'a_orgs_inst.open')) {
            throw MobileApiException::forbidden();
        }
    }

    // ---- shaping ------------------------------------------------------------------------------------------------

    private function rules(?College $college = null): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:150', Rule::unique('colleges', 'name')->ignore($college?->id)],
            'city' => ['nullable', 'string', 'max:100'],
            'principal' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    private function messages(): array
    {
        return [
            'name.required' => 'Institute name is required.',
            'name.unique' => 'An institute with that name already exists.',
            'email.email' => 'Enter a valid email address.',
            'active.boolean' => 'Active must be true or false.',
        ];
    }

    /** Spec field names to the columns of the colleges table. */
    private function payload(array $data): array
    {
        return array_filter([
            'name' => $data['name'],
            'city' => $data['city'] ?? null,
            'principal_name' => $data['principal'] ?? null,
            'mobile' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
        ], fn ($v) => $v !== null);
    }

    private function fresh(College $college): College
    {
        return $college->refresh()->loadCount('students');
    }

    private function statusKey(College $c): string
    {
        return strtolower($c->status->value);
    }

    private function item(College $c, bool $canWrite): array
    {
        return [
            'id' => (string) $c->id,
            'code' => $c->code,
            'name' => $c->name,
            'city' => $c->city,
            'principal' => $c->principal_name,
            'phone' => $c->mobile,
            'email' => $c->email,
            'status' => $this->statusKey($c),
            'status_label' => $c->status->value,
            'students' => (int) $c->students_count,
            'actions' => $canWrite ? ['edit', 'delete'] : [],
        ];
    }
}
