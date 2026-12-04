<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Exceptions\MobileApiException;
use App\Http\Controllers\Api\MobileApp\Concerns\AssessmentAccess;
use App\Http\Controllers\Api\MobileApp\Concerns\MapsQuestionBank;
use App\Models\QuestionGroup;
use App\Services\QuestionBankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Shared logic of the assessment-groups and quiz-groups screens: question groups of one type. */
abstract class GroupKindController extends MobileAppController
{
    use AssessmentAccess;
    use MapsQuestionBank;

    public function __construct(protected readonly QuestionBankService $bank) {}

    /** The group type this screen lists: "assessment" or "quiz". */
    abstract protected function groupType(): string;

    /** Singular name of what draws from the groups, used in messages ("assessment", "quiz"). */
    abstract protected function usedByNoun(): string;

    protected function listGroups(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireAuthor($user);

        $groups = $this->groups()->get();
        $actions = ['view', 'delete'];
        $rows = $groups->map(fn (QuestionGroup $g) => $this->groupItem($g, $actions));

        return $this->listResponse(
            $request,
            $rows,
            ['name'],
            [
                $this->stat('total', 'Groups', $groups->count(), 'collection', 'blue'),
                $this->stat('questions', 'Questions', (int) $groups->sum('questions_count'), 'question', 'green'),
                $this->stat('used', 'In use', $groups->filter(fn (QuestionGroup $g) => $g->quizzes_count > 0)->count(), 'check', 'amber'),
            ],
            [],
            [],
            ['create' => false, 'edit' => false, 'delete' => true, 'export' => false],
        );
    }

    protected function destroyGroup(Request $request, string $id): JsonResponse
    {
        $user = $this->actor($request);
        $this->requireAuthor($user);

        $group = $this->groups()->whereKey((int) $id)->first() ?? throw MobileApiException::notFound('Group not found.');
        if ($group->quizzes_count > 0) {
            $n = $group->quizzes_count;
            $noun = Str::plural($this->usedByNoun(), $n);
            throw MobileApiException::conflict("This group is used by {$n} {$noun}. Remove it from them first.");
        }
        if ($group->questions_count > 0) {
            throw MobileApiException::conflict("This group still has {$group->questions_count} question(s). Delete or move them first.");
        }
        $this->bank->deleteGroup($user, $group);

        return $this->deleted($group->id, "Group \"{$group->title}\" has been deleted.");
    }

    private function groups()
    {
        return QuestionGroup::where('type', $this->groupType())->withCount(['questions', 'quizzes'])->withSum('questions', 'marks')->orderBy('title');
    }
}
