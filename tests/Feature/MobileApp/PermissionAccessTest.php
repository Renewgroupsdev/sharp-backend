<?php

namespace Tests\Feature\MobileApp;

use App\Enums\Role;
use App\Models\User;
use App\Services\PermissionTree;
use App\Support\MobileAccess;
use App\Support\MobileRoleId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The mobile API follows Roles & Permissions: no module or action on the tree means "Unauthorized access.". */
class PermissionAccessTest extends TestCase
{
    use RefreshDatabase;

    private function base(User $u): string
    {
        return '/api/mobile/'.MobileRoleId::of($u->role);
    }

    public function test_every_role_scoped_route_has_a_rule_or_is_listed_as_open(): void
    {
        $known = array_merge(array_keys(MobileAccess::rules()), MobileAccess::OPEN);
        $missing = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/mobile/{role_id}/') || ! str_contains($route->getActionName(), 'MobileApp')) {
                continue;
            }
            $path = Str::after($route->uri(), 'api/mobile/{role_id}/');
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                if (! in_array("$method $path", $known, true)) {
                    $missing[] = "$method $path";
                }
            }
        }
        $this->assertSame([], $missing, 'Add these endpoints to App\Support\MobileAccess::rules() (or OPEN).');

        // And no rule points at a route that does not exist.
        $routes = collect(Route::getRoutes()->getRoutes())->flatMap(fn ($r) => array_map(fn ($m) => $m.' '.Str::after($r->uri(), 'api/mobile/{role_id}/'), $r->methods()))->all();
        $this->assertSame([], array_values(array_diff($known, $routes)));
    }

    public function test_a_role_without_the_module_is_refused_and_the_menu_hides_it(): void
    {
        $mentor = User::factory()->role(Role::Mentor)->create(['username' => 'mn', 'password' => 'Secret@123']);
        Sanctum::actingAs($mentor);

        // Mentors do not hold Institute Management by default.
        $this->getJson($this->base($mentor).'/institutes')->assertStatus(403)->assertJsonPath('message', 'Unauthorized access.')->assertJsonPath('code', 'FORBIDDEN');
        $this->getJson($this->base($mentor).'/roles')->assertStatus(403);
        $this->assertNotContains('colleges', array_column(\App\Support\MobileSession::menu(Role::Mentor), 'key'));
        $this->assertContains('attendance', array_column(\App\Support\MobileSession::menu(Role::Mentor), 'key'));
    }

    public function test_changing_the_permission_tree_changes_what_the_api_returns(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        Sanctum::actingAs($admin);
        $this->getJson($this->base($admin).'/institutes')->assertOk();

        // Take Institutes away from Admin on Roles & Permissions: the module and each of its actions (any one keeps the module open).
        $without = fn ($json) => json_encode(array_values(array_diff((array) json_decode($json, true), ['admin'])));
        $module = DB::table('permission_modules')->where('slug', 'a_orgs_inst')->first();
        DB::table('permission_modules')->where('id', $module->id)->update(['roles' => $without($module->roles)]);
        foreach (DB::table('permission_actions')->where('module_id', $module->id)->get() as $action) {
            DB::table('permission_actions')->where('id', $action->id)->update(['roles' => $without($action->roles)]);
        }

        $this->getJson($this->base($admin).'/institutes')->assertStatus(403)->assertJsonPath('message', 'Unauthorized access.');
        $this->assertNotContains('colleges', array_column(\App\Support\MobileSession::menu(Role::Admin), 'key'));
    }

    public function test_an_action_the_role_lacks_is_refused_even_when_it_can_view(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        Sanctum::actingAs($admin);
        $row = DB::table('permission_actions')->where('slug', 'a_orgs_inst.add')->first();
        DB::table('permission_actions')->where('id', $row->id)->update(['roles' => json_encode([])]);

        $this->getJson($this->base($admin).'/institutes')->assertOk();
        $this->postJson($this->base($admin).'/institutes', ['name' => 'X College', 'city' => 'Chennai'])->assertStatus(403)->assertJsonPath('message', 'Unauthorized access.');
    }

    public function test_the_access_endpoint_lists_modules_actions_and_every_endpoint_with_its_verdict(): void
    {
        $mentor = User::factory()->role(Role::Mentor)->create();
        Sanctum::actingAs($mentor);

        $data = $this->getJson($this->base($mentor).'/access')->assertOk()
            ->assertJsonStructure(['data' => ['role', 'menu', 'modules', 'actions', 'tabs', 'endpoints', 'summary']])->json('data');

        $this->assertSame('mentor', $data['role']['key']);
        $this->assertContains('a_attend_reports', array_column($data['modules'], 'slug'));
        $this->assertContains('a_attend_reports.mark', array_column($data['actions'], 'slug'));
        $verdict = array_column($data['endpoints'], 'allowed', 'endpoint');
        $this->assertTrue($verdict['POST attendance/manual']);
        $this->assertFalse($verdict['POST institutes']);
        $this->assertTrue($verdict['GET dashboard']);
        $this->assertSame(count($data['endpoints']), $data['summary']['endpoints_allowed'] + $data['summary']['endpoints_denied']);
    }

    public function test_own_data_endpoints_stay_open_to_every_role(): void
    {
        $trainer = User::factory()->role(Role::Trainer)->create();
        Sanctum::actingAs($trainer);

        foreach (['dashboard', 'profile', 'notifications', 'notifications/unread-count', 'permissions'] as $path) {
            $this->getJson($this->base($trainer).'/'.$path)->assertOk();
        }
        $this->getJson($this->base($trainer).'/users')->assertStatus(403);
    }
}
