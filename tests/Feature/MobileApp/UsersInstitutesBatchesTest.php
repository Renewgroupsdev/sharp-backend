<?php

namespace Tests\Feature\MobileApp;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\College;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UsersInstitutesBatchesTest extends TestCase
{
    use RefreshDatabase;

    private function actingAsRole(Role $role): string
    {
        Sanctum::actingAs(User::factory()->role($role)->create());

        return '/api/mobile/'.(array_search($role, Role::cases(), true) + 1);
    }

    public function test_user_list_has_the_standard_shape(): void
    {
        $base = $this->actingAsRole(Role::SuperAdmin);

        $this->getJson("$base/users")->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['items' => [['id', 'code', 'role', 'status', 'actions']], 'stats', 'filters', 'tabs', 'capabilities' => ['create']], 'meta' => ['pagination' => ['page', 'per_page', 'total', 'total_pages', 'has_more']]]);
    }

    public function test_admin_creates_an_institute_and_a_batch_and_a_student(): void
    {
        $base = $this->actingAsRole(Role::Admin);

        $college = $this->postJson("$base/institutes", ['name' => 'ABC College', 'city' => 'Madurai', 'active' => true])
            ->assertCreated()->assertJsonPath('code', 'CREATED')->assertJsonPath('data.item.name', 'ABC College');
        $collegeId = $college->json('data.item.id');

        $batch = $this->postJson("$base/batches", ['name' => 'SHARP Batch 01', 'start_date' => '2026-12-01', 'end_date' => '2027-03-01', 'seats' => 30, 'institute_ids' => [(int) $collegeId]])
            ->assertCreated()->assertJsonPath('data.item.institute_ids.0', $collegeId);

        $this->postJson("$base/users", ['role' => 'student', 'institute_id' => (int) $collegeId, 'batch' => (int) $batch->json('data.item.id'), 'name' => 'Keerthana V', 'username' => 'keerthana'])
            ->assertCreated()->assertJsonPath('data.item.role', 'student')->assertJsonPath('data.item.institute', 'ABC College')
            ->assertJsonStructure(['data' => ['temporary_password']]);
    }

    public function test_validation_errors_are_422(): void
    {
        $base = $this->actingAsRole(Role::Admin);
        User::factory()->create(['username' => 'taken']);

        $this->postJson("$base/users", ['role' => 'student', 'name' => 'X Y', 'username' => 'taken'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR')->assertJsonStructure(['errors' => ['institute_id', 'username']]);
        $this->postJson("$base/batches", ['name' => 'B', 'start_date' => '2026-12-10', 'end_date' => '2026-12-01', 'seats' => 5])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['end_date']]);
    }

    public function test_a_student_is_forbidden_from_writing(): void
    {
        $base = $this->actingAsRole(Role::Student);

        $this->postJson("$base/institutes", ['name' => 'Nope'])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->postJson("$base/batches", ['name' => 'Nope', 'start_date' => '2026-12-01', 'end_date' => '2027-01-01', 'seats' => 5])->assertForbidden();
        $this->postJson("$base/users", ['role' => 'student', 'name' => 'Nope'])->assertForbidden();
        $this->assertDatabaseMissing('colleges', ['name' => 'Nope']);
    }

    public function test_deleting_an_institute_or_batch_with_students_is_a_409(): void
    {
        $base = $this->actingAsRole(Role::Admin);
        $college = College::create(['name' => 'ABC College', 'code' => 'ABC']);
        $batch = Batch::create(['name' => 'SHARP Batch 01', 'start_date' => '2026-12-01', 'end_date' => '2027-01-01', 'seats' => 10]);
        User::factory()->create(['college_id' => $college->id, 'batch_id' => $batch->id]);

        $this->deleteJson("$base/institutes/{$college->id}")->assertStatus(409)->assertJsonPath('message', 'This institute still has 1 student.');
        $this->deleteJson("$base/batches/{$batch->id}")->assertStatus(409)->assertJsonPath('code', 'CONFLICT');
        $this->assertDatabaseHas('colleges', ['id' => $college->id]);
    }

    public function test_a_failing_write_is_rolled_back(): void
    {
        $base = $this->actingAsRole(Role::Admin);

        // The batch row is inserted first; the unknown course id then fails inside the same request.
        $this->postJson("$base/batches", ['name' => 'Rollback', 'start_date' => '2026-12-01', 'end_date' => '2027-01-01', 'seats' => 5, 'course_ids' => [999999]])
            ->assertStatus(422);
        $this->assertDatabaseMissing('batches', ['name' => 'Rollback']);

        // A real failure after the insert: the service audit step breaks, the whole write must vanish.
        $this->app->bind(AuditLogger::class, fn () => new class extends AuditLogger {
            public function record(?User $actor, string $action, ?string $target = null, ?string $details = null, ?array $changes = null): AuditLog
            {
                throw new \RuntimeException('audit down');
            }
        });
        $this->postJson("$base/institutes", ['name' => 'Ghost College'])->assertStatus(500)->assertJsonPath('code', 'SERVER_ERROR');
        $this->assertDatabaseMissing('colleges', ['name' => 'Ghost College']);
    }
}
