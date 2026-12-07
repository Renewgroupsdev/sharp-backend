<?php

namespace Tests\Feature\MobileApp;

use App\Enums\Role;
use App\Models\Attendance;
use App\Models\AttendanceRequest;
use App\Models\Batch;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\User;
use App\Support\MobileRoleId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceCertificatesCoursesTest extends TestCase
{
    use RefreshDatabase;

    private Batch $batch;

    private Course $course;

    private User $student;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->batch = Batch::create(['name' => 'Batch 1', 'start_date' => today()->subMonth(), 'end_date' => today()->addMonth(), 'seats' => 50, 'status' => 'running']);
        $this->course = Course::create(['title' => 'Communication', 'course_category_id' => CourseCategory::create(['name' => 'Soft'])->id, 'hours' => 6, 'status' => 'Draft']);
        $this->course->batches()->sync([$this->batch->id]);
        $this->student = User::factory()->create(['name' => 'Priya', 'batch_id' => $this->batch->id]);
        $this->admin = User::factory()->role(Role::Admin)->create(['name' => 'Admin']);
    }

    private function url(User $as, string $path): string
    {
        Sanctum::actingAs($as);

        return '/api/mobile/'.MobileRoleId::of($as->role).'/'.$path;
    }

    public function test_reports_list_has_the_standard_shape_and_marking_works(): void
    {
        $report = AttendanceRequest::create(['student_id' => $this->student->id, 'att_date' => today(), 'requested_status' => 'Present']);

        $this->getJson($this->url($this->admin, 'attendance/reports'))->assertOk()
            ->assertJsonPath('data.items.0.id', (string) $report->id)
            ->assertJsonPath('data.items.0.status', 'pending')
            ->assertJsonPath('data.items.0.actions', ['mark_present', 'mark_absent'])
            ->assertJsonStructure(['data' => ['items', 'stats', 'filters', 'tabs', 'capabilities'], 'meta' => ['pagination' => ['page', 'total', 'has_more']]]);

        $this->postJson($this->url($this->admin, "attendance/reports/{$report->id}/mark"), ['status' => 'present', 'actor_id' => (string) $this->admin->id])
            ->assertOk()->assertJsonPath('data.item.status', 'present')->assertJsonPath('data.item.marked_by', 'Admin');
        $this->assertDatabaseHas('attendance', ['student_id' => $this->student->id, 'status' => 'Present']);
    }

    public function test_validation_and_role_checks(): void
    {
        $this->postJson($this->url($this->admin, 'attendance/reports/bulk-mark'), ['ids' => [], 'status' => 'maybe'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_ERROR')->assertJsonStructure(['errors' => ['ids', 'status']]);

        $this->getJson($this->url($this->student, 'attendance/reports'))->assertForbidden();
        $this->getJson($this->url($this->student, 'certificates'))->assertOk(); // a student sees their own certificates only (see the student test below)
        $this->getJson('/api/mobile/'.MobileRoleId::of(Role::Mentor).'/certificates')->assertForbidden()->assertJsonPath('code', 'ROLE_MISMATCH');
    }

    public function test_manual_marks_unmarked_students_and_refuses_a_second_mark(): void
    {
        $this->getJson($this->url($this->admin, 'attendance/unmarked'))->assertOk()->assertJsonPath('data.items.0.name', 'Priya');

        $body = ['date' => today()->toDateString(), 'student_ids' => [(string) $this->student->id], 'status' => 'absent'];
        $this->postJson($this->url($this->admin, 'attendance/manual'), $body)->assertStatus(422);
        $this->postJson($this->url($this->admin, 'attendance/manual'), $body + ['remark' => 'On official duty'])->assertOk()->assertJsonPath('data.created', 1);
        $this->postJson($this->url($this->admin, 'attendance/manual'), $body + ['remark' => 'again'])->assertStatus(409);
        $this->assertSame(1, Attendance::count());
    }

    public function test_double_approve_is_a_conflict_and_a_failed_write_rolls_back(): void
    {
        $certificate = Certificate::create(['user_id' => $this->student->id, 'course_id' => $this->course->id]);

        $this->getJson($this->url($this->admin, 'certificates'))->assertOk()->assertJsonPath('data.items.0.actions', ['preview', 'approve', 'reject', 'delete']);
        $this->postJson($this->url($this->admin, "certificates/{$certificate->id}/approve"), ["override" => true])->assertOk()->assertJsonPath('data.item.status', 'issued');
        $this->postJson($this->url($this->admin, "certificates/{$certificate->id}/approve"))->assertStatus(409)->assertJsonPath('code', 'CONFLICT');

        // The second report belongs to a batch the mentor does not own, so the whole bulk mark fails and the first is not kept.
        $other = User::factory()->create(['name' => 'Other']);
        $a = AttendanceRequest::create(['student_id' => $this->student->id, 'att_date' => today(), 'requested_status' => 'Present']);
        $b = AttendanceRequest::create(['student_id' => $other->id, 'att_date' => today()->subDay(), 'requested_status' => 'Present']);
        $mentor = User::factory()->role(Role::Mentor)->create();
        $this->postJson($this->url($this->admin, 'attendance/reports/bulk-mark'), ['ids' => [(string) $a->id, (string) $b->id], 'status' => 'present', 'actor_id' => (string) $mentor->id])
            ->assertStatus(403);
        $this->assertTrue($a->refresh()->isPending());
        $this->assertSame(0, Attendance::count());
    }

    public function test_download_link_exists_only_for_issued_and_opens_the_certificate(): void
    {
        $certificate = Certificate::create(['user_id' => $this->student->id, 'course_id' => $this->course->id]);
        $this->getJson($this->url($this->admin, "certificates/{$certificate->id}/download"))->assertStatus(409);

        $this->postJson($this->url($this->admin, "certificates/{$certificate->id}/approve"), ['override' => true])->assertOk();
        $number = $certificate->refresh()->number;

        $link = $this->getJson($this->url($this->admin, "certificates/{$certificate->id}/download"))->assertOk()
            ->assertJsonPath('data.file_name', $number.'.html')->json('data');
        $this->assertNotEmpty($link['expires_at']);
        $this->assertStringContainsString('signature=', $link['url']);

        $this->app['auth']->forgetGuards();
        $this->get($link['url'])->assertOk()->assertSee($number, false)->assertSee($this->student->name, false);
        $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $link['url']))->assertStatus(403);

        $certificate->update(['status' => 'Cancelled']);
        $this->get($link['url'])->assertStatus(410);
    }

    public function test_the_list_preview_has_a_signed_image_url_and_the_detail_has_the_data_image(): void
    {
        $certificate = Certificate::create(['user_id' => $this->student->id, 'course_id' => $this->course->id]);

        $preview = $this->getJson($this->url($this->admin, 'certificates'))->assertOk()->json('data.items.0.preview');
        $this->assertArrayNotHasKey('image', $preview, 'The list stays light: a link, not the image itself.');
        $this->assertStringContainsString('signature=', $preview['image_url']);

        $this->app['auth']->forgetGuards();
        $res = $this->get($preview['image_url'])->assertOk()->assertHeader('Content-Type', 'image/svg+xml; charset=utf-8');
        $this->assertNotFalse(simplexml_load_string($res->getContent()), 'Not valid SVG.');
        $this->assertStringContainsString($this->student->name, $res->getContent());
        $this->get(preg_replace('/signature=[^&]+/', 'signature=bad', $preview['image_url']))->assertStatus(403);

        $detail = $this->getJson($this->url($this->admin, "certificates/{$certificate->id}"))->assertOk()->json('data.preview');
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $detail['image']);
        $this->assertNotEmpty($detail['image_url']);
    }
    public function test_the_list_carries_the_web_columns_and_flags(): void
    {
        $this->student->update(['org' => 'ABC College']);
        $certificate = Certificate::create(['user_id' => $this->student->id, 'course_id' => $this->course->id]);

        $row = $this->getJson($this->url($this->admin, 'certificates'))->assertOk()->json('data.items.0');
        $this->assertSame((string) $this->course->id, $row['course_id']);
        $this->assertSame('ABC College', $row['org']);
        $this->assertSame('Batch 1', $row['batch']);
        $this->assertMatchesRegularExpression('/^(—|\d+%) · (—|\d+%)/', $row['marks']);
        foreach (['photo', 'issue_date', 'cancel_reason', 'cancel_note', 'eligibility', 'override', 'edited', 'score_live', 'mentor'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }
        $this->assertNull($row['mentor']['decision']);

        // A rejected certificate can be issued again, as on the web.
        $this->postJson($this->url($this->admin, "certificates/{$certificate->id}/reject"), ['reason' => 'Not yet'])->assertOk();
        $this->getJson($this->url($this->admin, 'certificates'))->assertJsonPath('data.items.0.actions', ['preview', 'approve', 'delete']);
        $this->postJson($this->url($this->admin, "certificates/{$certificate->id}/approve"), ['override' => true])->assertOk()->assertJsonPath('data.item.status', 'issued');
    }

    public function test_a_mentor_reviews_but_never_issues(): void
    {
        $mentor = User::factory()->role(Role::Mentor)->create(['name' => 'Mentor A']);
        $this->course->update(['mentors' => ['Mentor A']]); // a mentor owns the batches of the courses that list them
        $certificate = Certificate::create(['user_id' => $this->student->id, 'course_id' => $this->course->id]);

        $this->postJson($this->url($mentor, "certificates/{$certificate->id}/review"), ['decision' => 'returned'])->assertStatus(422)->assertJsonStructure(['errors' => ['note']]);
        $this->postJson($this->url($mentor, "certificates/{$certificate->id}/review"), ['decision' => 'approved'])->assertOk()
            ->assertJsonPath('data.item.mentor.decision', 'approved')->assertJsonPath('data.item.status', 'pending');
        $this->postJson($this->url($mentor, "certificates/{$certificate->id}/approve"), [])->assertStatus(403);

        $this->postJson($this->url($this->admin, "certificates/{$certificate->id}/approve"), ['override' => true])->assertOk();
        $this->postJson($this->url($mentor, "certificates/{$certificate->id}/review"), ['decision' => 'approved'])->assertStatus(409);
    }

    public function test_a_student_sees_a_card_per_course_with_the_qr(): void
    {
        $certificate = Certificate::create(['user_id' => $this->student->id, 'course_id' => $this->course->id]);

        $card = $this->getJson($this->url($this->student, 'certificates/mine'))->assertOk()->json('data.items.0');
        $this->assertSame('Communication', $card['course']);
        $this->assertSame('Pending', $card['status']['text']);
        $this->assertStringContainsString('In review', $card['note']);
        $this->assertSame($certificate->id, (int) $card['certificate']['id']);
        $this->assertArrayNotHasKey('eligibility', $card['certificate'], 'Students do not see eligibility.');
        $this->assertStringStartsWith(config('sharp.frontend_url').'/certificate/', $card['qr']['url']);

        $this->getJson($this->url($this->admin, 'certificates/mine'))->assertStatus(403);
    }
    public function test_a_student_lists_and_opens_only_their_own_certificates(): void
    {
        $other = User::factory()->create(['name' => 'Someone Else', 'batch_id' => $this->batch->id]);
        $mine = Certificate::create(['user_id' => $this->student->id, 'course_id' => $this->course->id]);
        $theirs = Certificate::create(['user_id' => $other->id, 'course_id' => $this->course->id]);

        $list = $this->getJson($this->url($this->student, 'certificates'))->assertOk();
        $list->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', (string) $mine->id)->assertJsonPath('data.items.0.student_name', 'Priya');
        $list->assertJsonPath('data.stats.0.value', 1)->assertJsonPath('data.items.0.actions', ['preview']);
        $this->assertArrayNotHasKey('eligibility', $list->json('data.items.0'));

        $this->getJson($this->url($this->student, "certificates/{$mine->id}"))->assertOk();
        $this->getJson($this->url($this->student, "certificates/{$theirs->id}"))->assertStatus(404);
        $this->postJson($this->url($this->student, "certificates/{$mine->id}/approve"), [])->assertStatus(403);
    }
    public function test_courses_approve_delete_restore(): void
    {
        \Illuminate\Support\Facades\DB::table("permission_actions")->where("slug", "a_courses_list.delete")->update(["roles" => json_encode(["super_admin", "admin"])]); // Roles & Permissions: delete is off by default
        $this->getJson($this->url($this->admin, 'courses'))->assertOk()->assertJsonPath('data.items.0.actions', ['view', 'approve', 'delete']);
        $this->postJson($this->url($this->admin, "courses/{$this->course->id}/approve"), ["override" => true])->assertOk()->assertJsonPath('data.item.status', 'published');
        $this->postJson($this->url($this->admin, "courses/{$this->course->id}/approve"))->assertStatus(409);
        $this->deleteJson($this->url($this->admin, "courses/{$this->course->id}"))->assertOk()->assertJsonPath('code', 'DELETED');
        $this->getJson($this->url($this->admin, 'courses?deleted=1'))->assertOk()->assertJsonPath('data.items.0.actions', ['view', 'restore']);
        $this->postJson($this->url($this->admin, "courses/{$this->course->id}/restore"))->assertOk();
        $this->getJson($this->url($this->admin, 'course-categories'))->assertOk()->assertJsonPath('data.items.0.courses', 1);
    }
}
