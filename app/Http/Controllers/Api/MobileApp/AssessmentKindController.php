<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\AssessmentType;
use App\Enums\Role;
use App\Enums\SubmissionStatus;
use App\Exceptions\MobileApiException;
use App\Http\Controllers\Api\MobileApp\Concerns\AssessmentAccess;
use App\Http\Controllers\Api\MobileApp\Concerns\MapsQuestionBank;
use App\Models\Assessment;
use App\Models\AssessmentSubmission;
use App\Models\Course;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use App\Services\AssessmentService;
use App\Services\AuditLogger;
use App\Services\MyAssessmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Shared logic of assignments, assessments and quizzes (spec sections 16-18). They are one Assessment model told apart by `type`;
 * each concrete controller only names its type and delegates its actions here.
 */
abstract class AssessmentKindController extends MobileAppController
{
    use AssessmentAccess;
    use MapsQuestionBank;

    /** Spec settings key => [key inside Assessment->setup, label]. */
    private const SWITCHES = [
        'question_review' => ['review', 'Question review'],
        'multiple_attempts' => ['multi', 'Multiple attempts'],
        'show_explanation' => ['explanations', 'Show explanation'],
        'see_score_report' => ['score_report', 'See score report'],
        'random_questions' => ['random', 'Random questions'],
        'same_questions_page' => ['same_page', 'All questions on the same page'],
        'see_answer_sheets' => ['answer_sheets', 'See answer sheets'],
        'show_total_correct' => ['total_correct', 'Show total correct'],
    ];

    public function __construct(
        protected readonly AssessmentService $assessments,
        protected readonly MyAssessmentService $mine,
        protected readonly AuditLogger $audit,
    ) {}

    abstract protected function type(): AssessmentType;

    /** Singular name used in messages, e.g. "quiz". */
    abstract protected function noun(): string;

    /** Quizzes and assessments are answered from question groups; assignments are handed in as a file. */
    private function usesQuestions(): bool
    {
        return $this->type() !== AssessmentType::Assignment;
    }

    // ---- list ------------------------------------------------------------------------------------------------------

    protected function listKind(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireReader($user);

        $this->validate($request, [
            'status' => ['nullable', Rule::in(['all', 'draft', 'published', 'closed'])],
            'course' => ['nullable', 'string', 'max:150'],
        ], ['status.in' => 'Status must be draft, published or closed.'], $request->query());

        $all = $this->scoped($user);
        $status = $this->filterValue($request, 'status');
        $course = $this->filterValue($request, 'course');
        $shown = $all
            ->when($status, fn (Collection $c) => $c->filter(fn (Assessment $a) => $a->status->value === $status))
            ->when($course, fn (Collection $c) => $c->filter(fn (Assessment $a) => $a->course === $course));

        $questions = $this->questionCounts($shown);
        $enrolled = $this->enrolledCounts($shown);
        $rows = $shown->map(fn (Assessment $a) => $this->item($user, $a, (int) ($questions[$a->id] ?? 0), (int) ($enrolled[$a->course] ?? 0)));

        $count = fn (string $s) => $all->filter(fn (Assessment $a) => $a->status->value === $s)->count();
        $author = $this->isAuthor($user);

        return $this->listResponse(
            $request,
            $rows,
            ['title', 'course', 'module', 'topic'],
            [
                $this->stat('total', 'Total', $all->count(), 'assessment', 'blue'),
                $this->stat('published', 'Published', $count('published'), 'check', 'green'),
                $this->stat('draft', 'Draft', $count('draft'), 'edit', 'amber'),
                $this->stat('closed', 'Closed', $count('closed'), 'lock', 'red'),
            ],
            [
                $this->filter('status', 'Status', collect(['draft' => 'Draft', 'published' => 'Published', 'closed' => 'Closed'])
                    ->map(fn (string $label, string $key) => [$label, $count($key)])->all(), 'All status', 'filter', 'select', $status),
                $this->filter('course', 'Course', $all->groupBy('course')->map(fn (Collection $g, string $title) => [$title, $g->count()])->all(), 'All courses', 'course', 'select', $course),
            ],
            $author ? [$this->tab('list', 'List', $all->count()), $this->tab('settings', 'Settings')] : [$this->tab('list', 'List', $all->count())],
            ['create' => false, 'edit' => $author, 'delete' => $this->canDeleteItem($user), 'export' => false],
        );
    }

    // ---- show ------------------------------------------------------------------------------------------------------

    protected function showKind(Request $request, string $id): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireReader($user);
        $assessment = $this->find($user, $id);
        $item = $this->item($user, $assessment, $assessment->quizQuestionCount(), (int) ($this->enrolledCounts(collect([$assessment]))[$assessment->course] ?? 0));

        if (! $this->usesQuestions()) {
            return $this->success(['item' => $item, 'students' => $this->isAuthor($user) ? $this->studentRows($assessment) : [], 'actions' => $item['actions']]);
        }

        // Questions carry the answers, so a learner gets neither the groups nor the questions.
        $groups = collect();
        $questions = collect();
        if ($this->isAuthor($user)) {
            $groups = $assessment->groups()->withCount('questions')->withSum('questions', 'marks')->orderBy('title')->get();
            $questions = Question::with('group:id,title')->whereIn('question_group_id', $groups->pluck('id'))->orderBy('id')->get();
        }
        $rowActions = $this->isAuthor($user) ? ['view', 'delete'] : [];

        return $this->success([
            'item' => $item,
            'groups' => $groups->map(fn (QuestionGroup $g) => $this->groupBrief($g))->values()->all(),
            'questions' => $questions->map(fn (Question $q) => $this->questionItem($q, $rowActions))->values()->all(),
            'actions' => $item['actions'],
        ]);
    }

    /** Where to fetch the assignment brief: the authenticated web endpoint, with the app's normal bearer token. */
    protected function downloadKind(Request $request, string $id): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireReader($user);
        $assessment = $this->find($user, $id);
        if (! $assessment->attachment_name || ! $assessment->attachment_path) {
            throw MobileApiException::notFound('This assignment has no attachment.');
        }

        return $this->success(['url' => $this->attachmentUrl($assessment), 'file_name' => $assessment->attachment_name]);
    }

    // ---- settings --------------------------------------------------------------------------------------------------

    protected function settingsKind(Request $request, string $id): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireAuthor($user);

        return $this->success($this->settingsPayload($this->find($user, $id)));
    }

    protected function updateSettingsKind(Request $request, string $id): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireAuthor($user);
        $assessment = $this->find($user, $id);
        $this->requireCourseAccess($user, $assessment->course);

        $this->validate($request, ['values' => ['required', 'array']], ['values.required' => 'Send the settings as { "values": { ... } }.']);
        $rules = ['time_per_question' => ['sometimes', 'required', 'integer', 'min:1', 'max:999']]
            + array_fill_keys(array_keys(self::SWITCHES), ['sometimes', 'required', 'boolean'])
            + ['answer_sheet' => ['sometimes', 'required', Rule::in(['correct', 'wrong', 'hidden'])]];
        if ($this->usesQuestions()) {
            $rules += [
                'pass_percent' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
                'group_ids' => ['sometimes', 'array'],
                'group_ids.*' => ['integer', 'distinct', Rule::exists('question_groups', 'id')->where('type', $this->type()->value)],
            ];
        }
        if ($this->type() === AssessmentType::Quiz) {
            $rules['questions_per_student'] = ['sometimes', 'required', 'integer', 'min:0', 'max:999'];
        }
        // Errors are keyed by the bare setting name (errors.time_per_question), so the values object is validated on its own.
        $input = $this->validate($request, $rules, [
            'time_per_question.min' => 'Time per question must be at least 1 minute.',
            'time_per_question.max' => 'Time per question cannot be more than 999 minutes.',
            'pass_percent.min' => 'Pass percent must be between 1 and 100.',
            'pass_percent.max' => 'Pass percent must be between 1 and 100.',
            'questions_per_student.max' => 'Questions per student cannot be more than 999.',
            'answer_sheet.in' => 'Answer sheet must be correct, wrong or hidden.',
            'group_ids.*.exists' => 'Choose question groups that belong to this '.$this->noun().'.',
        ], $request->input('values'));

        $setup = ($assessment->setup ?? []) + AssessmentService::DEFAULT_SETUP;
        if (isset($input['time_per_question'])) {
            $setup['per_question'] = $input['time_per_question'];
        }
        foreach (self::SWITCHES as $key => [$field]) {
            if (array_key_exists($key, $input)) {
                $setup[$field] = (bool) $input[$key];
            }
        }
        if (isset($input['answer_sheet'])) {
            $setup['answer_sheet'] = $input['answer_sheet'] === 'hidden' ? 'none' : $input['answer_sheet'];
        }
        if (isset($input['questions_per_student'])) {
            $setup['question_count'] = $input['questions_per_student'];
        }

        if ($this->usesQuestions()) {
            $data = $setup + ['min_percent' => $input['pass_percent'] ?? $assessment->min_percent];
            if (array_key_exists('group_ids', $input)) {
                $data['group_ids'] = array_map('intval', $input['group_ids']);
            }
            $assessment = $this->assessments->saveSetup($user, $assessment, $data);
        } else {
            // An assignment has no attempt cap or groups: its settings live only in `setup`.
            $assessment->update(['setup' => $setup]);
            $this->audit->record($user, 'Updated assignment settings', (string) $assessment->id, $assessment->title);
        }

        return $this->updated(['values' => $this->settingsPayload($assessment->refresh()->load('groups:id'))['values']], 'Settings saved.');
    }

    // ---- delete ----------------------------------------------------------------------------------------------------

    protected function destroyKind(Request $request, string $id): JsonResponse
    {
        $user = $this->actor($request);
        if (! $this->canDeleteItem($user)) {
            throw MobileApiException::forbidden('You do not have permission to delete this '.$this->noun().'.');
        }
        $assessment = $this->find($user, $id);
        $this->assessments->delete($user, $assessment);

        return $this->deleted($assessment->id, ucfirst($this->noun())." \"{$assessment->title}\" has been deleted.");
    }

    // ---- helpers ---------------------------------------------------------------------------------------------------

    /** What the caller may see: authors the library (a mentor only the courses they teach), a student the published items of their courses. */
    private function scoped(User $user): Collection
    {
        $type = $this->type()->value;

        return $this->isAuthor($user)
            ? $this->assessments->list(['type' => $type], $user)->values()
            : $this->mine->visible($user)->with('groups:id')->where('type', $type)->orderBy('id')->get();
    }

    private function find(User $user, string $id): Assessment
    {
        return $this->scoped($user)->first(fn (Assessment $a) => $a->id === (int) $id)
            ?? throw MobileApiException::notFound(ucfirst($this->noun()).' not found.');
    }

    /** @return array<int, int> questions drawn from each assessment's groups */
    private function questionCounts(Collection $assessments): array
    {
        if (! $this->usesQuestions() || $assessments->isEmpty()) {
            return [];
        }

        return DB::table('assessment_question_group as g')->join('questions as q', 'q.question_group_id', '=', 'g.question_group_id')
            ->whereIn('g.assessment_id', $assessments->pluck('id'))->groupBy('g.assessment_id')
            ->selectRaw('g.assessment_id, COUNT(*) AS n')->pluck('n', 'assessment_id')->all();
    }

    /** @return array<string, int> students enrolled in each course title (through the batches that take it) */
    private function enrolledCounts(Collection $assessments): array
    {
        if ($this->usesQuestions() || $assessments->isEmpty()) {
            return [];
        }

        return DB::table('courses as c')->join('batch_course as bc', 'bc.course_id', '=', 'c.id')->join('users as u', 'u.batch_id', '=', 'bc.batch_id')
            ->where('u.role', Role::Student->value)->whereNull('c.deleted_at')->whereIn('c.title', $assessments->pluck('course')->unique())
            ->groupBy('c.title')->selectRaw('c.title, COUNT(DISTINCT u.id) AS n')->pluck('n', 'title')->all();
    }

    /** @return list<string> */
    private function rowActions(User $user, Assessment $a): array
    {
        return array_values(array_filter([
            'view',
            $this->canDeleteItem($user) ? 'delete' : null,
            ! $this->usesQuestions() && $a->attachment_name && $a->attachment_path ? 'download' : null,
        ]));
    }

    private function item(User $user, Assessment $a, int $questions, int $enrolled): array
    {
        $base = [
            'id' => (string) $a->id,
            'title' => $a->title,
            'course' => $a->course,
            'module' => $a->module,
            'topic' => $a->topic,
        ];
        $actions = $this->rowActions($user, $a);

        if ($this->usesQuestions()) {
            return $base + [
                'pass_percent' => (int) $a->min_percent,
                'status' => $a->status->value,
                'group_ids' => $a->groups->pluck('id')->map(fn ($id) => (string) $id)->values()->all(),
                'marks' => (int) $a->max_marks,
                'questions' => $questions,
                'actions' => $actions,
            ];
        }

        return $base + [
            'due_date' => $a->due_date?->toDateString(),
            'marks' => (int) $a->max_marks,
            'min_percent' => (int) $a->min_percent,
            'instructions' => $a->description,
            'attachment' => $a->attachment_name && $a->attachment_path
                ? ['name' => $a->attachment_name, 'size_kb' => $this->sizeKb($a->attachment_size), 'url' => $this->attachmentUrl($a)]
                : null,
            'status' => $a->status->value,
            'students_count' => $enrolled,
            'actions' => $actions,
        ];
    }

    private function attachmentUrl(Assessment $a): string
    {
        return url("/api/web/assessments/{$a->id}/attachment?download=1");
    }

    /** Sizes are stored as text ("120 KB", "1.5 MB"). */
    private function sizeKb(?string $size): int
    {
        $n = (float) str_replace(',', '', (string) $size);

        return (int) round(str_contains((string) $size, 'MB') ? $n * 1024 : $n);
    }

    /** @return list<array<string, mixed>> the students of the course with their latest hand-in */
    private function studentRows(Assessment $a): array
    {
        $batches = Course::where('title', $a->course)->first()?->batches()->pluck('batches.id') ?? collect();
        $latest = AssessmentSubmission::where('assessment_id', $a->id)->orderBy('submission_no')->get()->keyBy('student_id');

        return User::where('role', Role::Student->value)->whereIn('batch_id', $batches)->orderBy('name')->get(['id', 'name', 'public_id'])
            ->map(function (User $s) use ($latest) {
                $sub = $latest->get($s->id);

                return [
                    'id' => (string) $s->id,
                    'name' => $s->name,
                    'code' => $s->public_id,
                    'state' => $sub === null ? 'pending' : ($sub->status === SubmissionStatus::Graded ? 'graded' : 'submitted'),
                    'submitted_on' => $sub?->submitted_at?->toDateString(),
                    'marks' => $sub?->marks_obtained === null ? null : (float) $sub->marks_obtained,
                ];
            })->all();
    }

    /** @return array{values: array<string, mixed>, schema: array<string, mixed>} */
    private function settingsPayload(Assessment $a): array
    {
        $setup = ($a->setup ?? []) + AssessmentService::DEFAULT_SETUP;
        $values = ['time_per_question' => max(1, (int) $setup['per_question'])];
        foreach (self::SWITCHES as $key => [$field]) {
            $values[$key] = (bool) $setup[$field];
        }
        $values['answer_sheet'] = $setup['answer_sheet'] === 'none' ? 'hidden' : $setup['answer_sheet'];

        $schema = [
            'switches' => collect(self::SWITCHES)->map(fn (array $s, string $key) => ['key' => $key, 'label' => $s[1]])->values()->all(),
            'answer_sheet' => [
                ['value' => 'correct', 'label' => 'Show correct answers'],
                ['value' => 'wrong', 'label' => 'Show only wrong answers'],
                ['value' => 'hidden', 'label' => "Don't reveal answers"],
            ],
            'time_per_question' => ['min' => 1, 'max' => 999, 'label' => 'Time per question (minutes)'],
        ];
        $extra = [];

        if ($this->usesQuestions()) {
            $values['pass_percent'] = (int) $a->min_percent;
            $values['group_ids'] = $a->groups->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
            $schema['pass_percent'] = ['min' => 1, 'max' => 100, 'label' => 'Pass percent'];
            $schema['groups'] = QuestionGroup::where('type', $this->type()->value)->withCount('questions')->withSum('questions', 'marks')->orderBy('title')->get()
                ->map(fn (QuestionGroup $g) => $this->groupBrief($g))->all();
            $extra['total_marks'] = (int) $a->max_marks;
        }
        if ($this->type() === AssessmentType::Quiz) {
            $values['questions_per_student'] = (int) $setup['question_count'];
            $schema['questions_per_student'] = ['min' => 0, 'max' => 999, 'hint' => '0 gives everyone all questions. Any other number gives each student that many questions picked from the groups.'];
        }

        return ['values' => $values, 'schema' => $schema] + $extra;
    }
}
