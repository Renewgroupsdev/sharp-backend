<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\Role;
use App\Services\PermissionTree;
use App\Support\MobileAccess;
use App\Support\MobileRoleId;
use App\Support\MobileSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Roles are a fixed set here (App\Enums\Role), so the app can read them and what each may use; changing the permission tree
 * stays on the web app's Roles & Permissions screen.
 */
class RoleController extends MobileAppController
{
    public function __construct(private readonly PermissionTree $tree) {}

    public function index(Request $request): JsonResponse
    {
        return $this->read(fn () => $this->success(['items' => array_map(fn (array $r) => [
            'id' => (string) $r['id'],
            'key' => $r['key'],
            'name' => MobileSession::roleLabel(Role::from($r['key'])),
            'current' => MobileRoleId::of($this->actor($request)->role) === $r['id'],
        ], MobileRoleId::all())]));
    }

    /** What the caller's role may use: modules, actions and tabs of the permission tree. */
    public function permissions(Request $request): JsonResponse
    {
        return $this->read(fn () => $this->success($this->tree->forRole($this->actor($request)->role->value)));
    }

    /**
     * Everything the signed-in role may do, in one place (for the tester and the app): its modules, actions and tabs with their
     * names from Roles & Permissions, the side menu, and every mobile endpoint with whether this role may call it and why.
     */
    public function access(Request $request): JsonResponse
    {
        return $this->read(function () use ($request) {
            $user = $this->actor($request);
            $perm = $this->tree->forRole($user->role->value);
            $moduleNames = DB::table('permission_modules')->pluck('name', 'slug');
            $actionRows = DB::table('permission_actions')->join('permission_modules', 'permission_modules.id', '=', 'permission_actions.module_id')
                ->get(['permission_actions.slug', 'permission_actions.name', 'permission_modules.slug as module']);
            $actionNames = $actionRows->pluck('name', 'slug');
            $moduleOf = $actionRows->pluck('module', 'slug');

            $endpoints = [];
            foreach (MobileAccess::rules() as $key => $rule) {
                $endpoints[] = [
                    'endpoint' => $key,
                    'needs_module' => $rule[0],
                    'needs_action' => $rule[1] ?? null,
                    'allowed' => MobileAccess::allows($perm, $rule),
                ];
            }
            foreach (MobileAccess::OPEN as $key) {
                $endpoints[] = ['endpoint' => $key, 'needs_module' => null, 'needs_action' => null, 'allowed' => true];
            }

            return $this->success([
                'role' => ['id' => MobileRoleId::of($user->role), 'key' => $user->role->value, 'name' => MobileSession::roleLabel($user->role)],
                'menu' => MobileSession::menu($user->role, $perm),
                'modules' => collect($perm['modules'])->map(fn (string $s) => ['slug' => $s, 'name' => $moduleNames[$s] ?? $s])->values()->all(),
                'actions' => collect($perm['actions'])->map(fn (string $s) => ['slug' => $s, 'name' => $actionNames[$s] ?? $s, 'module' => $moduleOf[$s] ?? null])->values()->all(),
                'tabs' => $perm['tabs'],
                'endpoints' => $endpoints,
                'summary' => [
                    'modules' => count($perm['modules']),
                    'actions' => count($perm['actions']),
                    'endpoints_allowed' => count(array_filter($endpoints, fn (array $e) => $e['allowed'])),
                    'endpoints_denied' => count(array_filter($endpoints, fn (array $e) => ! $e['allowed'])),
                ],
            ]);
        });
    }
}
