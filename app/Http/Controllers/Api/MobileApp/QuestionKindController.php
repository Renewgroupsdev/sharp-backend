<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Exceptions\MobileApiException;
use App\Http\Controllers\Api\MobileApp\Concerns\AssessmentAccess;
use App\Http\Controllers\Api\MobileApp\Concerns\MapsQuestionBank;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\QuestionBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Shared logic of the assessment-questions and quiz-questions screens: the questions of the groups of one type. */
abstract class QuestionKindController extends MobileAppController
{
    use AssessmentAccess;
    use MapsQuestionBank;

    public function __construct(protected readonly QuestionBankService $bank) {}

    /** The group type this screen lists: "assessment" or "quiz". */
    abstract protected function groupType(): string;

    protected function listQuestions(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireAuthor($user);

        $this->validate($request, [
            'group' => ['nullable', 'regex:/^(all|\d+)$/'],
            'type' => ['nullable', 'string', 'max:30'],
        ], ['group.regex' => 'Group must be a group id.'], $request->query());

        $group = $this->filterValue($request, 'group');
        $type = $this->filterValue($request, 'type');
        $actions = ['view', 'delete'];

        $all = $this->questions()->get()->map(fn (Question $q) => $this->questionItem($q, $actions));
        $groups = QuestionGroup::where('type', $this->groupType())->withCount('questions')->orderBy('title')->get();
        $shown = $all
            ->when($group, fn (Collection $c) => $c->filter(fn (array $r) => $r['group_id'] === $group))
            ->when($type, fn (Collection $c) => $c->filter(fn (array $r) => $r['type'] === $type));

        return $this->listResponse(
            $request,
            $shown,
            ['text', 'group'],
            [
                $this->stat('total', 'Questions', $all->count(), 'question', 'blue'),
                $this->stat('marks', 'Total marks', (int) $all->sum('marks'), 'chart', 'green'),
            ],
            [
                $this->filter('group', 'Group', $groups->mapWithKeys(fn (QuestionGroup $g) => [(string) $g->id => [$g->title, $g->questions_count]])->all(), 'All groups', 'collection', 'select', $group),
                $this->filter('type', 'Type', $all->groupBy('type')->map(fn (Collection $g, string $key) => [$this->typeLabel($key), $g->count()])->all(), 'All types', 'filter', 'select', $type),
            ],
            [],
            ['create' => false, 'edit' => false, 'delete' => true, 'export' => false],
        );
    }

    protected function destroyQuestion(Request $request, string $id): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireAuthor($user);

        $question = $this->questions()->whereKey((int) $id)->first() ?? throw MobileApiException::notFound('Question not found.');
        $this->bank->deleteQuestion($user, $question);

        return $this->deleted($question->id, 'Question deleted.');
    }

    private function questions()
    {
        return Question::with('group:id,title')->whereHas('group', fn ($g) => $g->where('type', $this->groupType()))->orderBy('id');
    }

    private function typeLabel(string $key): string
    {
        return match ($key) {
            'multiple' => 'Multiple answers',
            'single' => 'Single answer',
            'truefalse' => 'True / false',
            'long' => 'Long answer',
            default => ucfirst(str_replace('_', ' ', $key)),
        };
    }
}
