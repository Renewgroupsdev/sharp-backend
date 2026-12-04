<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\RecordStatus;
use App\Enums\Role;
use App\Models\CourseCategory;
use App\Services\CourseCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/** Course categories (spec 15, Categories tab). Read-only on mobile; staff see inactive ones too. */
class CourseCategoryController extends MobileAppController
{
    public function __construct(private readonly CourseCategoryService $categories) {}

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $this->validate($request, ['status' => ['nullable', Rule::in(['all', 'active', 'inactive'])]], ['status.in' => 'status must be active or inactive.']);

            $all = $this->categories->list()
                ->when(! $actor->hasRole(...Role::staff()), fn (Collection $c) => $c->filter(fn (CourseCategory $x) => $x->status === RecordStatus::Active));
            $status = $this->filterValue($request, 'status');
            $active = $all->filter(fn (CourseCategory $x) => $x->status === RecordStatus::Active)->count();

            return $this->listResponse(
                $request,
                $all->when($status, fn (Collection $c, $v) => $c->filter(fn (CourseCategory $x) => strtolower($x->status->value) === $v))
                    ->map(fn (CourseCategory $x) => [
                        'id' => (string) $x->id,
                        'name' => $x->name,
                        'description' => $x->description,
                        'courses' => $x->courses_count,
                        'active' => $x->status === RecordStatus::Active,
                        'actions' => [],
                    ]),
                ['name', 'description'],
                [
                    $this->stat('total', 'Total', $all->count(), 'tag', 'blue'),
                    $this->stat('active', 'Active', $active, 'check', 'green'),
                    $this->stat('inactive', 'Inactive', $all->count() - $active, 'close', 'amber'),
                ],
                [$this->filter('status', 'Status', ['active' => ['Active', $active], 'inactive' => ['Inactive', $all->count() - $active]], 'All status', 'filter', 'select', $status)],
            );
        });
    }
}
