<?php

namespace Tests\Feature\MobileApp;

use App\Enums\Role;
use App\Models\Assessment;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use App\Support\MobileRoleId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssessmentsQuizzesTest extends TestCase
{
    use RefreshDatabase;

    private function as(Role $role): string
    {
        Sanctum::actingAs(User::factory()->role($role)->create());

        return '/api/mobile/'.MobileRoleId::of($role);
    }

    private function quizWithGroup(): array
    {
        $group = QuestionGroup::create(['title' => 'Basics', 'type' => 'quiz']);
        Question::create(['question_group_id' => $group->id, 'type' => 'multiple_choice', 'marks' => 2, 'text' => 'Pick', 'data' => ['opts' => ['a', 'b'], 'correct' => [0]]]);
        $quiz = Assessment::create(['type' => 'quiz', 'title' => 'Quiz 1', 'course' => 'Communication', 'status' => 'published', 'attempts' => 0, 'min_percent' => 60]);
        $quiz->groups()->sync([$group->id]);

        return [$quiz, $group];
    }

    public function test_list_has_the_standard_shape(): void
    {
        [$quiz, $group] = $this->quizWithGroup();
        $base = $this->as(Role::Admin);

        $this->getJson("$base/quizzes")->assertOk()
            ->assertJsonPath('data.items.0.id', (string) $quiz->id)
            ->assertJsonPath('data.items.0.group_ids.0', (string) $group->id)
            ->assertJsonPath('data.items.0.questions', 1)
            ->assertJsonPath('data.items.0.marks', 0)
            ->assertJsonPath('data.items.0.actions', ['view', 'delete'])
            ->assertJsonPath('data.stats.0.key', 'total')
            ->assertJsonPath('data.capabilities.delete', true)
            ->assertJsonPath('meta.pagination.total', 1);

        $this->getJson("$base/quizzes?status=bogus")->assertUnprocessable();
        $this->getJson("$base/quiz-questions")->assertOk()->assertJsonPath('data.items.0.type', 'single')
            ->assertJsonPath('data.items.0.options.0.correct', true);
    }

    public function test_settings_round_trip_and_validation(): void
    {
        [$quiz, $group] = $this->quizWithGroup();
        $base = $this->as(Role::Admin);

        $values = ['time_per_question' => 5, 'multiple_attempts' => false, 'answer_sheet' => 'hidden', 'pass_percent' => 70, 'questions_per_student' => 3, 'group_ids' => [(string) $group->id]];
        $this->putJson("$base/quizzes/{$quiz->id}/settings", ['values' => $values])->assertOk()->assertJsonPath('code', 'UPDATED');

        $this->getJson("$base/quizzes/{$quiz->id}/settings")->assertOk()
            ->assertJsonPath('data.values.time_per_question', 5)
            ->assertJsonPath('data.values.multiple_attempts', false)
            ->assertJsonPath('data.values.answer_sheet', 'hidden')
            ->assertJsonPath('data.values.pass_percent', 70)
            ->assertJsonPath('data.values.questions_per_student', 3)
            ->assertJsonPath('data.values.group_ids.0', (string) $group->id);
        $this->assertSame('none', $quiz->refresh()->setup['answer_sheet']);
        $this->assertSame(70, $quiz->min_percent);

        $this->putJson("$base/quizzes/{$quiz->id}/settings", ['values' => ['time_per_question' => 1000]])
            ->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR')->assertJsonStructure(['errors' => ['time_per_question']]);
    }

    public function test_assignment_settings_are_stored_in_setup(): void
    {
        $assignment = Assessment::create(['type' => 'assignment', 'title' => 'Essay', 'course' => 'C', 'status' => 'published', 'attempts' => 1, 'min_percent' => 50, 'max_marks' => 20]);
        $base = $this->as(Role::Admin);

        $this->putJson("$base/assignments/{$assignment->id}/settings", ['values' => ['question_review' => false]])->assertOk();
        $this->getJson("$base/assignments/{$assignment->id}/settings")->assertJsonPath('data.values.question_review', false);
        $this->getJson("$base/assignments/{$assignment->id}")->assertOk()->assertJsonPath('data.item.marks', 20)->assertJsonStructure(['data' => ['item', 'students', 'actions']]);
    }

    public function test_deleting_a_group_in_use_is_a_conflict(): void
    {
        \Illuminate\Support\Facades\DB::table("permission_actions")->where("slug", "a_assess_groups.delete")->update(["roles" => json_encode(["super_admin", "admin"])]); // Roles & Permissions: delete is off by default

        [, $group] = $this->quizWithGroup();
        $base = $this->as(Role::Admin);

        $this->deleteJson("$base/quiz-groups/{$group->id}")->assertStatus(409)
            ->assertJsonPath('message', 'This group is used by 1 quiz. Remove it from them first.');
    }

    public function test_a_student_cannot_delete(): void
    {
        [$quiz] = $this->quizWithGroup();
        $base = $this->as(Role::Student);

        $this->deleteJson("$base/quizzes/{$quiz->id}")->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_a_failed_write_rolls_back(): void
    {
        \Illuminate\Support\Facades\DB::table("permission_actions")->where("slug", "a_assess_quiz.delete")->update(["roles" => json_encode(["super_admin", "admin"])]); // Roles & Permissions: delete is off by default

        [$quiz] = $this->quizWithGroup();
        $base = $this->as(Role::Admin);
        $other = QuestionGroup::create(['title' => 'Other', 'type' => 'assessment']);

        // The group belongs to another type: the whole request fails and answers 422 (the transaction is rolled back).
        $this->putJson("$base/quizzes/{$quiz->id}/settings", ['values' => ['time_per_question' => 9, 'group_ids' => [$other->id]]])->assertUnprocessable();

        $this->deleteJson("$base/quizzes/{$quiz->id}")->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertDatabaseMissing('assessments', ['id' => $quiz->id]);
    }
}
