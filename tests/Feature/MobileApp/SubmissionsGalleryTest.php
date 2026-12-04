<?php

namespace Tests\Feature\MobileApp;

use App\Enums\Role;
use App\Models\Assessment;
use App\Models\GalleryItem;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\MobileRoleId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class SubmissionsGalleryTest extends TestCase
{
    use RefreshDatabase;

    private Question $mcq;

    private Question $long;

    private QuizAttempt $attempt;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $group = QuestionGroup::create(['title' => 'Basics']);
        $this->mcq = Question::create(['question_group_id' => $group->id, 'type' => 'multiple_choice', 'marks' => 2, 'text' => 'Pick B', 'data' => ['opts' => ['A', 'B'], 'correct' => [1]]]);
        $this->long = Question::create(['question_group_id' => $group->id, 'type' => 'long_answer', 'marks' => 5, 'text' => 'Write an email', 'data' => ['rubric' => 'Clear subject']]);
        $quiz = Assessment::create(['type' => 'quiz', 'title' => 'Basics quiz', 'course' => 'Communication', 'status' => 'published', 'min_percent' => 60, 'attempts' => 0, 'setup' => ['multi' => true]]);
        $quiz->groups()->sync([$group->id]);

        $student = User::factory()->create(['name' => 'Priya']);
        $this->attempt = QuizAttempt::create([
            'assessment_id' => $quiz->id, 'student_id' => $student->id, 'attempt_no' => 1,
            'question_order' => [$this->mcq->id, $this->long->id],
            'started_at' => now()->subMinutes(10), 'submitted_at' => now()->subMinutes(5),
            'marks' => 2, 'total' => 7, 'result_percent' => 100, 'passed' => true, 'needs_manual_grading' => true, 'time_taken_sec' => 300,
            'answers' => [
                ['question_id' => $this->mcq->id, 'answer' => [1], 'marks' => 2, 'correct' => true],
                ['question_id' => $this->long->id, 'answer' => 'Hello', 'marks' => 0, 'correct' => null],
            ],
        ]);
    }

    private function url(User $user, string $path): string
    {
        return '/api/mobile/'.MobileRoleId::of($user->role).'/'.$path;
    }

    private function actAs(Role $role): User
    {
        $user = User::factory()->role($role)->create();
        Sanctum::actingAs($user);

        return $user;
    }

    private function markUrl(User $user): string
    {
        return $this->url($user, "submissions/attempts/{$this->attempt->id}/answers/{$this->long->id}/mark");
    }

    public function test_quiz_list_has_the_standard_shape(): void
    {
        $user = $this->actAs(Role::Ob);

        $this->getJson($this->url($user, 'submissions/quizzes'))->assertOk()
            ->assertJsonPath('data.items.0.student', 'Priya')
            ->assertJsonPath('data.items.0.status', 'review')
            ->assertJsonPath('data.items.0.attempts.0.id', (string) $this->attempt->id)
            ->assertJsonPath('data.items.0.actions', ['view'])
            ->assertJsonPath('data.capabilities.mark', true)
            ->assertJsonPath('data.filters.0.options.0.value', 'all')
            ->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonCount(5, 'data.stats')
            ->assertJsonCount(3, 'data.tabs');

        $this->getJson($this->url($user, 'submissions/quizzes?status=passed'))->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson($this->url($user, 'submissions/quizzes?range=99'))->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR');
    }

    public function test_marking_a_long_answer_recomputes_the_attempt(): void
    {
        $user = $this->actAs(Role::Ob);

        $this->postJson($this->markUrl($user), ['marks' => 4, 'feedback' => 'Good structure.'])->assertOk()
            ->assertJsonPath('data.item.marks', 6)
            ->assertJsonPath('data.item.total_marks', 7)
            ->assertJsonPath('data.item.percent', 86)
            ->assertJsonPath('data.item.status', 'passed');

        $this->assertSame(6, $this->attempt->fresh()->marks);
        $this->getJson($this->url($user, "submissions/attempts/{$this->attempt->id}"))->assertOk()
            ->assertJsonPath('data.item.answers.1.awarded', 4)
            ->assertJsonPath('data.item.answers.1.actions', ['mark']);
    }

    public function test_marks_out_of_range_are_refused(): void
    {
        $user = $this->actAs(Role::Ob);

        $this->postJson($this->markUrl($user), ['marks' => 9])->assertUnprocessable()
            ->assertJsonPath('errors.marks.0', 'Marks must be from 0 to 5.');
        $this->postJson($this->markUrl($user), ['marks' => -1])->assertUnprocessable();
        $this->assertSame(2, $this->attempt->fresh()->marks);
    }

    public function test_only_the_right_roles_may_mark_or_read(): void
    {
        $student = $this->actAs(Role::Student);
        $this->postJson($this->markUrl($student), ['marks' => 3])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        $admin = $this->actAs(Role::Admin);
        $this->postJson($this->markUrl($admin), ['marks' => 3])->assertForbidden();

        $trainer = $this->actAs(Role::Trainer);
        $this->getJson($this->url($trainer, 'submissions/quizzes'))->assertForbidden();

        // A role id that is not the caller's own is refused by the role middleware.
        $this->getJson('/api/mobile/'.MobileRoleId::of(Role::Ob).'/submissions/quizzes')->assertForbidden();
    }

    public function test_upload_creates_an_event_and_bad_files_are_refused(): void
    {
        $user = $this->actAs(Role::Admin);
        $url = $this->url($user, 'gallery/events');

        $this->postJson($url, [
            'title' => 'Orientation', 'event_name' => 'Orientation Day', 'date' => '2026-11-01',
            'files' => [UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg'), UploadedFile::fake()->create('v.mp4', 100, 'video/mp4')],
        ])->assertCreated()
            ->assertJsonPath('code', 'CREATED')
            ->assertJsonPath('data.item.event_name', 'Orientation Day')
            ->assertJsonPath('data.item.counts', ['files' => 2, 'photos' => 1, 'videos' => 1])
            ->assertJsonPath('data.item.items.0.type', 'photo');
        $this->assertSame(2, GalleryItem::count());
        Storage::disk('local')->assertExists(GalleryItem::first()->file_path);

        $this->postJson($url, ['title' => 'Bad', 'files' => [UploadedFile::fake()->create('x.exe', 10)]])
            ->assertUnprocessable()->assertJsonStructure(['errors' => ['files']]);
        $this->assertSame(2, GalleryItem::count());

        $this->getJson($url)->assertOk()
            ->assertJsonPath('data.items.0.counts.files', 2)
            ->assertJsonPath('data.capabilities.upload', true)
            ->assertJsonPath('data.capabilities.limits.max_files', 20);
    }

    public function test_a_failed_upload_rolls_back_and_removes_the_files(): void
    {
        $user = $this->actAs(Role::Admin);
        $this->mock(AuditLogger::class, fn ($m) => $m->shouldReceive('record')->andThrow(new RuntimeException('boom')));

        $this->postJson($this->url($user, 'gallery/events'), [
            'title' => 'Lost', 'files' => [UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg')],
        ])->assertStatus(500)->assertJsonPath('code', 'SERVER_ERROR');

        $this->assertSame(0, GalleryItem::count());
        $this->assertSame([], Storage::disk('local')->allFiles('gallery'));
    }
}
