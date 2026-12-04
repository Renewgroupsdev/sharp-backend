<?php

namespace Tests\Feature\MobileApp;

use App\Enums\Role;
use App\Models\User;
use App\Support\AuthCookie;
use App\Support\MobileRoleId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The web API (/api/web) and the mobile-app API (/api/mobile) must run side by side without touching each other. */
class WebMobileSeparationTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_api_keeps_its_own_error_envelope(): void
    {
        $this->getJson('/api/web/me')->assertStatus(401)->assertJsonPath('ok', false)->assertJsonMissingPath('success');
        $this->getJson('/api/mobile/me')->assertStatus(401)->assertJsonPath('ok', false)->assertJsonMissingPath('success');
        $this->getJson('/api/mobile/1/dashboard')->assertStatus(401)->assertJsonPath('success', false)->assertJsonMissingPath('ok');

        $this->postJson('/api/web/auth/login', [])->assertStatus(422)->assertJsonPath('ok', false);
        $this->postJson('/api/mobile/auth/login', [])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR');
        $this->getJson('/api/mobile/nope/nope')->assertStatus(404)->assertJsonPath('ok', false); // unknown URLs keep the older format
        $this->getJson('/api/web/nope')->assertStatus(404)->assertJsonPath('ok', false);
    }

    public function test_each_api_keeps_its_own_success_shape(): void
    {
        $user = User::factory()->role(Role::Admin)->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/web/me')->assertOk()->assertJsonPath('ok', true)->assertJsonMissingPath('success');
        $this->getJson('/api/mobile/'.MobileRoleId::of(Role::Admin).'/profile')->assertOk()->assertJsonPath('success', true)->assertJsonMissingPath('ok');
    }

    public function test_the_web_cookie_is_ignored_by_the_mobile_api(): void
    {
        $user = User::factory()->role(Role::Admin)->create();
        $token = $user->createToken('web')->plainTextToken;

        $this->withUnencryptedCookie(AuthCookie::NAME, $token)->getJson('/api/mobile/auth/bootstrap')->assertStatus(401);
    }

    public function test_the_role_id_guard_does_not_touch_web_routes(): void
    {
        Sanctum::actingAs(User::factory()->role(Role::Mentor)->create());

        $this->getJson('/api/web/me')->assertOk();
        $this->getJson('/api/mobile/'.MobileRoleId::of(Role::SuperAdmin).'/profile')->assertStatus(403)->assertJsonPath('code', 'ROLE_MISMATCH');
    }

    public function test_data_written_by_the_mobile_api_is_visible_to_the_web_api(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        Sanctum::actingAs($admin);
        $role = MobileRoleId::of(Role::Admin);

        $id = $this->postJson("/api/mobile/$role/institutes", ['name' => 'Shared College', 'city' => 'Chennai', 'principal' => 'Dr X', 'phone' => '9876543210', 'email' => 'c@example.com', 'active' => true])
            ->assertCreated()->json('data.item.id');

        $web = $this->getJson('/api/web/colleges')->assertOk()->json();
        $this->assertContains('Shared College', collect($web['colleges'] ?? $web['data'] ?? [])->pluck('name')->all());
        $this->assertNotEmpty($id);
    }

    public function test_the_older_mobile_routes_keep_working_next_to_the_app_routes(): void
    {
        User::factory()->role(Role::Admin)->create(['username' => 'boss', 'password' => 'Secret@123']);

        // One login URL answers both: the new envelope plus the top-level keys older clients read.
        $r = $this->postJson('/api/mobile/auth/login', ['username' => 'boss', 'password' => 'Secret@123'])->assertOk();
        $r->assertJsonPath('success', true)->assertJsonPath('ok', true)
            ->assertJsonStructure(['token', 'user' => ['id', 'role'], 'data' => ['token', 'menu']]);

        $token = $r->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/me')->assertOk()->assertJsonPath('ok', true)->assertJsonMissingPath('success');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/mobile/colleges')->assertOk()->assertJsonPath('ok', true);
    }
}
