<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\AssessmentType;
use App\Enums\QuestionType;
use App\Enums\Role;
use App\Enums\SubmissionStatus;
use App\Exceptions\MobileApiException;
use App\Models\AssessmentSubmission;
use App\Models\Question;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\PermissionTree;
use App\Services\QuizAttemptService;
use App\Support\AvatarStore;
use App\Support\StudentScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Submissions (spec section 19): quiz and assessment attempts grouped per student and assessment, assignment
 * submissions, one attempt sheet, and manual marking of a long answer.
 *
 * Who: super admin, admin, OB, mentor (own students), institution (own college) and student (own work) read;
 * only OB and mentor mark, and only with the "a_attempts_marking.mark" permission. A student's sheet hides the answer key.
 * Ids: an attempt id is the plain quiz_attempts id and an answer id is the question id (the route patterns are numeric);
 * a grouped row id is "{assessment_id}-{student_id}".
 */
class SubmissionController extends MobileAppController
{
    private const VIEWERS = [Role::SuperAdmin, Role::Admin, Role::Ob, Role::Mentor, Role::Institution, Role::Student];

    private const MARKERS = [Role::Ob, Role::Mentor];

    /** Attempt outcome -> filter value of the screen. */
    private const STATUS = [
        QuizAttempt::PASSED => 'passed',
        QuizAttempt::NOT_PASSED => 'failed',
        QuizAttempt::NEEDS_REVIEW => 'review',
        QuizAttempt::TIMED_OUT => 'timedout',
        QuizAttempt::IN_PROGRESS => 'progress',
    ];

    private const STATUS_LABEL = [
        'passed' => 'Passed', 'failed' => 'Not passed', 'review' => 'Needs review', 'timedout' => 'Timed out', 'progress' => 'In progress',
    ];

    private const ASSIGNMENT_STATUS = [
        'waiting' => 'Waiting', 'under_review' => 'Under review', 'graded' => 'Graded',
    ];

    public function __construct(private readonly QuizAttemptService $attempts, private readonly PermissionTree $permissions) {}

    public function quizzes(Request $request, string $role_id): JsonResponse
    {
        return $this->read(fn () => $this->attemptList($request, AssessmentType::Quiz));
    }

    public function assessments(Request $request, string $role_id): JsonResponse
    {
        return $this->read(fn () => $this->attemptList($request, AssessmentType::Assessment));
    }

    public function assignments(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->viewer($request);
            $this->validate($request, [
                'status' => ['nullable', 'in:all,'.implode(',', array_keys(self::ASSIGNMENT_STATUS))],
                'range' => ['nullable', 'in:all,7,30'],
                'assignment' => ['nullable', 'regex:/^(all|\d+)$/'],
            ], ['assignment.regex' => 'Choose a valid assignment.']);
            $status = $this->filterValue($request, 'status');
            $assignment = $this->filterValue($request, 'assignment');
            $range = $this->filterValue($request, 'range');

            $all = StudentScope::apply(
                AssessmentSubmission::query()
                    ->with(['assessment:id,type,title,course,due_date,max_marks', 'student:id,public_id,name,avatar_url'])
                    ->whereHas('assessment', fn (Builder $a) => $a->where('type', AssessmentType::Assignment->value)),
                $actor,
                'assessment_submissions.student_id'
            )->orderByDesc('submitted_at')->get();

            $inRange = $this->withinRange($all, $range, fn (AssessmentSubmission $s) => $s->submitted_at);
            $rows = $inRange
                ->when($status, fn (Collection $c) => $c->filter(fn (AssessmentSubmission $s) => $this->assignmentStatus($s) === $status))
                ->when($assignment, fn (Collection $c) => $c->filter(fn (AssessmentSubmission $s) => (string) $s->assessment_id === $assignment));

            $byStatus = $inRange->countBy(fn (AssessmentSubmission $s) => $this->assignmentStatus($s));
            $titles = $all->mapWithKeys(fn (AssessmentSubmission $s) => [(string) $s->assessment_id => $s->assessment?->title ?? 'Assignment']);
            $assignmentOptions = $titles->map(fn (string $title, string $id) => [$title, $all->where('assessment_id', (int) $id)->count()])->all();

            return $this->listResponse(
                $request,
                $rows->map(fn (AssessmentSubmission $s) => $this->assignmentItem($s))->values(),
                ['student', 'code', 'assignment', 'course'],
                [
                    $this->stat('submissions', 'Submissions', $rows->count(), 'inbox'),
                    $this->stat('waiting', 'Waiting', $rows->filter(fn ($s) => $this->assignmentStatus($s) === 'waiting')->count(), 'clock', 'amber'),
                    $this->stat('under_review', 'Under review', $rows->filter(fn ($s) => $this->assignmentStatus($s) === 'under_review')->count(), 'eye', 'blue'),
                    $this->stat('graded', 'Graded', $rows->filter(fn ($s) => $this->assignmentStatus($s) === 'graded')->count(), 'check', 'green'),
                ],
                [
                    $this->filter('status', 'Status', collect(self::ASSIGNMENT_STATUS)->map(fn (string $l, string $k) => [$l, (int) ($byStatus[$k] ?? 0)])->all(), 'All status', 'filter', 'select', $status),
                    $this->filter('assignment', 'Assignment', $assignmentOptions, 'All assignments', 'assignment', 'select', $assignment),
                    $this->rangeFilter($all, $range, fn (AssessmentSubmission $s) => $s->submitted_at),
                ],
                $this->tabs($actor),
                ['mark' => false],
            );
        });
    }

    public function attempt(Request $request, string $role_id, string $attempt_id): JsonResponse
    {
        return $this->read(function () use ($request, $attempt_id) {
            $actor = $this->viewer($request);
            $attempt = $this->findAttempt($actor, (int) $attempt_id);

            return $this->success(['item' => $this->sheet($attempt, $actor)]);
        });
    }

    public function markAnswer(Request $request, string $role_id, string $attempt_id, string $answer_id): JsonResponse
    {
        return $this->write(function () use ($request, $attempt_id, $answer_id) {
            $actor = $this->viewer($request);
            if (! $this->canMark($actor)) {
                throw MobileApiException::forbidden('Only a mentor or OB can mark answers.');
            }
            $attempt = $this->findAttempt($actor, (int) $attempt_id);

            $question = ctype_digit($answer_id) && in_array((int) $answer_id, $attempt->question_order ?? [], true) ? Question::find((int) $answer_id) : null;
            if (! $question) {
                throw MobileApiException::notFound('Answer not found.');
            }
            if ($question->type !== QuestionType::LongAnswer) {
                throw MobileApiException::conflict('Only a long answer can be marked by hand.');
            }
            if (! $this->markable($attempt)) {
                throw MobileApiException::conflict('Only a submitted attempt can be marked.');
            }

            $message = "Marks must be from 0 to {$question->marks}.";
            $data = $this->validate($request, [
                'marks' => ['required', 'integer', 'min:0', 'max:'.$question->marks],
                'feedback' => ['nullable', 'string', 'max:500'],
            ], array_fill_keys(['marks.required', 'marks.integer', 'marks.min', 'marks.max'], $message));

            $marked = $this->attempts->gradeQuestion($actor, $attempt, $question->id, (int) $data['marks'], $data['feedback'] ?? null);

            return $this->updated(['item' => $this->sheet($marked->fresh(['assessment', 'student']), $actor)], 'Answer marked.');
        });
    }

    // ---- quizzes and assessments ------------------------------------------------------------------------------------

    private function attemptList(Request $request, AssessmentType $type): JsonResponse
    {
        $actor = $this->viewer($request);
        $this->validate($request, [
            'status' => ['nullable', 'in:all,'.implode(',', self::STATUS)],
            'range' => ['nullable', 'in:all,7,30'],
        ]);
        $status = $this->filterValue($request, 'status');
        $range = $this->filterValue($request, 'range');

        $all = $this->scopedAttempts($actor, $type)->with(['assessment:id,type,title,course,min_percent', 'student:id,public_id,name,avatar_url'])->get();
        $inRange = $this->withinRange($all, $range, fn (QuizAttempt $a) => $a->started_at);
        $rows = $status ? $inRange->filter(fn (QuizAttempt $a) => $this->attemptStatus($a) === $status) : $inRange;
        $byStatus = $inRange->countBy(fn (QuizAttempt $a) => $this->attemptStatus($a));
        $canMark = $this->canMark($actor);

        $items = $rows->groupBy(fn (QuizAttempt $a) => $a->assessment_id.'-'.$a->student_id)
            ->map(fn (Collection $group, string $id) => $this->groupItem($id, $group))
            ->sortByDesc('last_attempt_at')->values();

        return $this->listResponse(
            $request,
            $items,
            ['student', 'code', 'title', 'course'],
            [
                $this->stat('students', 'Students', $rows->pluck('student_id')->unique()->count(), 'users'),
                $this->stat('attempts', 'Attempts', $rows->count(), 'quiz', 'blue'),
                $this->stat('passed', 'Passed', $rows->filter(fn ($a) => $this->attemptStatus($a) === 'passed')->count(), 'check', 'green'),
                $this->stat('failed', 'Not passed', $rows->filter(fn ($a) => $this->attemptStatus($a) === 'failed')->count(), 'close', 'red'),
                $this->stat('review', 'Needs review', $rows->filter(fn ($a) => $this->attemptStatus($a) === 'review')->count(), 'eye', 'amber'),
            ],
            [
                $this->filter('status', 'Status', collect(self::STATUS_LABEL)->map(fn (string $l, string $k) => [$l, (int) ($byStatus[$k] ?? 0)])->all(), 'All status', 'filter', 'select', $status),
                $this->rangeFilter($all->when($status, fn (Collection $c) => $c->filter(fn ($a) => $this->attemptStatus($a) === $status)), $range, fn (QuizAttempt $a) => $a->started_at),
            ],
            $this->tabs($actor),
            ['mark' => $canMark],
        );
    }

    /** One row per student and assessment, with its attempts newest first. */
    private function groupItem(string $id, Collection $group): array
    {
        $attempts = $group->sortByDesc('attempt_no')->values();
        $latest = $attempts->first();
        $statuses = $attempts->map(fn (QuizAttempt $a) => $this->attemptStatus($a));
        $status = $statuses->contains('review') ? 'review' : ($statuses->contains('passed') ? 'passed' : $statuses->first());
        $best = $attempts->whereNotNull('submitted_at')->max('result_percent');
        $last = $attempts->map(fn (QuizAttempt $a) => $a->submitted_at ?? $a->started_at)->sortDesc()->first();

        return [
            'id' => $id,
            'student' => $latest->student?->name,
            'code' => $latest->student?->public_id,
            'avatar_url' => AvatarStore::url($latest->student?->avatar_url),
            'title' => $latest->assessment?->title,
            'course' => $latest->assessment?->course,
            'pass_percent' => $latest->assessment?->min_percent,
            'attempts_count' => $attempts->count(),
            'best_percent' => $best === null ? null : (int) $best,
            'last_attempt_at' => $this->iso($last),
            'status' => $status,
            'status_label' => self::STATUS_LABEL[$status],
            'attempts' => $attempts->map(fn (QuizAttempt $a) => [
                'id' => (string) $a->id,
                'no' => $a->attempt_no,
                'submitted_at' => $this->iso($a->submitted_at),
                'percent' => $a->submitted_at ? $a->result_percent : null,
                'status' => $this->attemptStatus($a),
                'actions' => ['view'],
            ])->all(),
            'actions' => ['view'],
        ];
    }

    /** The attempt sheet: marks, counts and every question with the student's answer. */
    private function sheet(QuizAttempt $attempt, User $actor): array
    {
        $attempt->loadMissing('assessment:id,type,title,course,min_percent', 'student:id,public_id,name,avatar_url');
        $questions = collect($this->attempts->questions($attempt));
        $canMark = $this->canMark($actor) && $this->markable($attempt);
        $showKey = $actor->role !== Role::Student;

        return [
            'id' => (string) $attempt->id,
            'no' => $attempt->attempt_no,
            'student' => $attempt->student?->name,
            'code' => $attempt->student?->public_id,
            'title' => $attempt->assessment?->title,
            'pass_percent' => $attempt->assessment?->min_percent,
            'marks' => (int) $attempt->marks,
            'total_marks' => (int) $attempt->total,
            'percent' => (int) $attempt->result_percent,
            'time_taken_seconds' => $attempt->time_taken_sec,
            'started_at' => $this->iso($attempt->started_at),
            'submitted_at' => $this->iso($attempt->submitted_at),
            'status' => $this->attemptStatus($attempt),
            'correct' => $questions->where('correct', true)->count(),
            'wrong' => $questions->where('correct', false)->count(),
            'answers' => $questions->map(function (array $q) use ($canMark, $showKey) {
                $long = $q['type'] === QuestionType::LongAnswer;

                return [
                    'id' => (string) $q['id'],
                    'question' => $q['text'],
                    'type' => $q['type']->value,
                    'long' => $long,
                    'max_marks' => $q['marks'],
                    'awarded' => $q['needs_marking'] ? null : $q['marks_awarded'],
                    'student_answer' => $q['your_answer'],
                    'correct_answer' => $showKey ? $q['correct_answer'] : null,
                    'feedback' => $q['feedback'],
                    'actions' => $long && $canMark ? ['mark'] : [],
                ];
            })->values()->all(),
        ];
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function viewer(Request $request): User
    {
        $actor = $this->actor($request);
        if (! in_array($actor->role, self::VIEWERS, true)) {
            throw MobileApiException::forbidden('Your role cannot see submissions.');
        }

        return $actor;
    }

    private function canMark(User $actor): bool
    {
        return in_array($actor->role, self::MARKERS, true) && $this->permissions->allows($actor->role->value, 'a_attempts_marking.mark');
    }

    /** A submitted attempt the system did not close on its own can be marked. */
    private function markable(QuizAttempt $attempt): bool
    {
        return $attempt->submitted_at !== null && $attempt->outcome() !== QuizAttempt::TIMED_OUT;
    }

    private function findAttempt(User $actor, int $id): QuizAttempt
    {
        $attempt = QuizAttempt::with(['assessment:id,type,title,course,min_percent', 'student:id,public_id,name,batch_id,college_id,avatar_url'])->find($id)
            ?? throw MobileApiException::notFound('Attempt not found.');
        if (! StudentScope::allows($actor, $attempt->student)) {
            throw MobileApiException::forbidden('You cannot view this student.');
        }

        return $attempt;
    }

    private function scopedAttempts(User $actor, AssessmentType $type): Builder
    {
        return StudentScope::apply(
            QuizAttempt::query()->whereHas('assessment', fn (Builder $a) => $a->where('type', $type->value)),
            $actor,
            'quiz_attempts.student_id'
        );
    }

    /** @return list<array<string, mixed>> */
    private function tabs(User $actor): array
    {
        $groups = fn (AssessmentType $type) => $this->scopedAttempts($actor, $type)->get(['quiz_attempts.assessment_id', 'quiz_attempts.student_id'])
            ->unique(fn (QuizAttempt $a) => $a->assessment_id.'-'.$a->student_id)->count();
        $assignments = StudentScope::apply(
            AssessmentSubmission::query()->whereHas('assessment', fn (Builder $a) => $a->where('type', AssessmentType::Assignment->value)),
            $actor,
            'assessment_submissions.student_id'
        )->count();

        return [
            $this->tab('quiz', 'Quizzes', $groups(AssessmentType::Quiz)),
            $this->tab('assessment', 'Assessments', $groups(AssessmentType::Assessment)),
            $this->tab('assignment', 'Assignments', $assignments),
        ];
    }

    private function attemptStatus(QuizAttempt $attempt): string
    {
        return self::STATUS[$attempt->outcome()];
    }

    private function assignmentStatus(AssessmentSubmission $submission): string
    {
        return match ($submission->status) {
            SubmissionStatus::UnderReview => 'under_review',
            SubmissionStatus::Graded, SubmissionStatus::Returned => 'graded',
            default => 'waiting',
        };
    }

    private function assignmentItem(AssessmentSubmission $s): array
    {
        $status = $this->assignmentStatus($s);

        return [
            'id' => (string) $s->id,
            'student' => $s->student?->name,
            'code' => $s->student?->public_id,
            'avatar_url' => AvatarStore::url($s->student?->avatar_url),
            'version' => $s->submission_no,
            'assignment' => $s->assessment?->title,
            'course' => $s->assessment?->course,
            'due' => $this->iso($s->assessment?->due_date),
            'submitted' => $this->iso($s->submitted_at),
            'status' => $status,
            'status_label' => self::ASSIGNMENT_STATUS[$status],
            'score' => $s->marks_obtained === null ? null : (float) $s->marks_obtained,
            'out_of' => $s->assessment?->max_marks,
            'review' => $s->feedback,
            'actions' => ['view'],
        ];
    }

    /** Keeps the rows dated within the last `$range` days; null means all. */
    private function withinRange(Collection $rows, ?string $range, \Closure $date): Collection
    {
        return $range === null ? $rows : $rows->filter(fn ($r) => ($d = $date($r)) !== null && $d->greaterThanOrEqualTo(now()->subDays((int) $range)));
    }

    private function rangeFilter(Collection $rows, ?string $range, \Closure $date): array
    {
        return $this->filter('range', 'Period', [
            '7' => ['Last 7 days', $this->withinRange($rows, '7', $date)->count()],
            '30' => ['Last 30 days', $this->withinRange($rows, '30', $date)->count()],
        ], 'All time', 'calendar', 'select', $range);
    }

    private function iso(?CarbonInterface $date): ?string
    {
        return $date?->toIso8601ZuluString('second');
    }
}
