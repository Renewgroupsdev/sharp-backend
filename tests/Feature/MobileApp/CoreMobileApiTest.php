<?php

namespace Tests\Feature\MobileApp;

use App\Enums\Role;
use App\Models\Notification;
use App\Models\User;
use App\Support\MobileRoleId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Auth, role-id guard, dashboard, profile, notifications, uploads and the collection / tester URLs. */
class CoreMobileApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/mobile';

    private function envelope(): array
    {
        return ['success', 'code', 'message', 'data', 'meta', 'errors'];
    }

    public function test_login_returns_token_user_permissions_menu_and_nav(): void
    {
        User::factory()->role(Role::Admin)->create(['username' => 'boss', 'password' => 'Secret@123']);

        $r = $this->postJson(self::BASE.'/auth/login', ['username' => ' Boss ', 'password' => 'Secret@123'])
            ->assertOk()->assertJsonStructure($this->envelope())->assertJsonPath('success', true);

        $this->assertNotEmpty($r->json('data.token'));
        $this->assertSame(MobileRoleId::of(Role::Admin), $r->json('data.user.role_id'));
        $this->assertContains('users', array_column($r->json('data.menu'), 'key'));
        $this->assertSame(['home', 'community', 'profile'], array_column($r->json('data.nav'), 'key'));
        $this->assertArrayHasKey('modules', $r->json('data.permissions'));
    }

    public function test_login_validation_and_bad_credentials_use_the_envelope(): void
    {
        $this->postJson(self::BASE.'/auth/login', [])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR')->assertJsonStructure(['errors' => ['username', 'password']]);

        User::factory()->create(['username' => 'amy', 'password' => 'Secret@123']);
        $this->postJson(self::BASE.'/auth/login', ['username' => 'amy', 'password' => 'wrong'])
            ->assertStatus(401)->assertJsonPath('success', false)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_suspended_user_cannot_sign_in(): void
    {
        User::factory()->suspended()->create(['username' => 'gone', 'password' => 'Secret@123']);

        $this->postJson(self::BASE.'/auth/login', ['username' => 'gone', 'password' => 'Secret@123'])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_every_endpoint_needs_a_token_and_the_role_id_must_match(): void
    {
        $this->getJson(self::BASE.'/1/dashboard')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');

        $mentor = User::factory()->role(Role::Mentor)->create();
        Sanctum::actingAs($mentor);
        $this->getJson(self::BASE.'/'.MobileRoleId::of(Role::SuperAdmin).'/dashboard')->assertStatus(403)->assertJsonPath('code', 'ROLE_MISMATCH');
        $this->getJson(self::BASE.'/'.MobileRoleId::of(Role::Mentor).'/profile')->assertOk();
        $this->getJson(self::BASE.'/mentor/profile')->assertOk(); // the role key works too
    }

    public function test_bootstrap_logout_and_refresh(): void
    {
        $user = User::factory()->role(Role::Student)->create(['username' => 'stu', 'password' => 'Secret@123']);
        $token = $this->postJson(self::BASE.'/auth/login', ['username' => 'stu', 'password' => 'Secret@123'])->json('data.token');

        $this->withToken($token)->getJson(self::BASE.'/auth/bootstrap')->assertOk()->assertJsonPath('data.user.id', (string) $user->id);

        $new = $this->withToken($token)->postJson(self::BASE.'/auth/refresh')->assertOk()->json('data.token');
        $this->assertNotSame($token, $new);
        $this->assertSame(1, $user->tokens()->count());

        $this->app['auth']->forgetGuards();
        $this->withToken($new)->postJson(self::BASE.'/auth/logout')->assertOk();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_dashboard_and_profile(): void
    {
        $admin = User::factory()->role(Role::Admin)->create();
        Sanctum::actingAs($admin);
        $role = MobileRoleId::of(Role::Admin);

        $this->getJson(self::BASE."/$role/dashboard")->assertOk()
            ->assertJsonStructure(['data' => ['focus', 'quick_actions', 'kpis', 'attentionTitle', 'attention', 'activity']]);
        $this->getJson(self::BASE."/$role/profile")->assertOk()
            ->assertJsonPath('data.user.emp_code', $admin->public_id)->assertJsonPath('data.user.role_name', 'Admin');
    }

    public function test_notifications_list_read_and_read_all(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $mine = Notification::create(['user_id' => $user->id, 'type' => 'certificate', 'title' => 'Certificate approved', 'body' => 'Issued.']);
        Notification::create(['user_id' => $user->id, 'type' => 'attendance', 'title' => 'Marked', 'body' => 'Present']);
        $theirs = Notification::create(['user_id' => $other->id, 'type' => 'certificate', 'title' => 'Not yours']);
        Sanctum::actingAs($user);
        $role = MobileRoleId::of(Role::Student);

        $this->getJson(self::BASE."/$role/notifications")->assertOk()->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.1.kind', 'certificate')->assertJsonPath('meta.pagination.total', 2);
        $this->getJson(self::BASE."/$role/notifications?kind=attendance")->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson(self::BASE."/$role/notifications/unread-count")->assertOk()->assertJsonPath('data.count', 2);

        $this->postJson(self::BASE."/$role/notifications/{$mine->id}/read")->assertOk()->assertJsonPath('data.item.read', true);
        $this->postJson(self::BASE."/$role/notifications/{$theirs->id}/read")->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->postJson(self::BASE."/$role/notifications/read-all")->assertOk()->assertJsonPath('data.updated', 1);
    }

    public function test_upload_validates_and_stores_the_file(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $role = MobileRoleId::of(Role::Student);

        $this->postJson(self::BASE."/$role/uploads", ['type' => 'nope'])->assertStatus(422)->assertJsonStructure(['errors' => ['type']]);
        $this->postJson(self::BASE."/$role/uploads", ['type' => 'image', 'file' => UploadedFile::fake()->create('a.exe', 5)])->assertStatus(422)->assertJsonStructure(['errors' => ['file']]);

        $r = $this->postJson(self::BASE."/$role/uploads", ['type' => 'image', 'file' => UploadedFile::fake()->image('a.png')])
            ->assertCreated()->assertJsonPath('code', 'CREATED')->assertJsonStructure(['data' => ['id', 'url', 'thumb_url', 'mime', 'size']]);
        Storage::disk('local')->assertExists('mobile-uploads/'.$user->id.'/'.$r->json('data.id').'.png');
    }

    public function test_postman_collection_and_tester_are_public_urls(): void
    {
        $c = $this->getJson(self::BASE.'/collection')->assertOk()->assertJsonPath('info.name', 'Sharp Mobile API')->json();
        $this->assertNotEmpty($c['item']);
        $names = collect($c['item'])->pluck('name')->all();
        $this->assertContains('01 Auth', $names);
        $this->assertSame('{{token}}', $c['auth']['bearer'][0]['value']);

        $this->getJson(self::BASE.'/collection/routes')->assertOk()->assertJsonPath('success', true);
        $this->get(self::BASE.'/tester')->assertOk()->assertSee('Sharp API Client', false);
    }
}
