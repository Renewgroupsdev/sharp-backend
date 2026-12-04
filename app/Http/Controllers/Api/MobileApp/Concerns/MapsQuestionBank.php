<?php

namespace App\Http\Controllers\Api\MobileApp\Concerns;

use App\Enums\QuestionType;
use App\Models\Question;
use App\Models\QuestionGroup;

/** Item shapes of question groups and questions (spec sections 17 and 18). */
trait MapsQuestionBank
{
    /** @return array{id: string, name: string, questions: int, marks: int} */
    protected function groupBrief(QuestionGroup $group): array
    {
        return [
            'id' => (string) $group->id,
            'name' => $group->title,
            'questions' => (int) ($group->questions_count ?? $group->questions()->count()),
            'marks' => (int) ($group->questions_sum_marks ?? $group->questions()->sum('marks')),
        ];
    }

    /** @param list<string> $actions */
    protected function groupItem(QuestionGroup $group, array $actions): array
    {
        return $this->groupBrief($group) + ['used_by' => (int) $group->quizzes_count, 'actions' => $actions];
    }

    /** multiple / single / truefalse / long; a type the app has no name for (sorting, matching, puzzle) keeps its own key. */
    protected function questionKind(Question $question): string
    {
        $data = $question->data ?? [];

        return match ($question->type) {
            QuestionType::MultipleChoice => count($data['correct'] ?? []) > 1 ? 'multiple'
                : (collect($data['opts'] ?? [])->map(fn ($o) => strtolower(trim((string) (is_array($o) ? ($o['text'] ?? '') : $o))))->sort()->values()->all() === ['false', 'true'] ? 'truefalse' : 'single'),
            QuestionType::ShortAnswer, QuestionType::LongAnswer => 'long',
            default => $question->type->value,
        };
    }

    /** @param list<string> $actions */
    protected function questionItem(Question $question, array $actions): array
    {
        $data = $question->data ?? [];
        $correct = array_map('intval', $data['correct'] ?? []);
        $options = $question->type === QuestionType::MultipleChoice
            ? collect($data['opts'] ?? [])->map(fn ($o, $i) => ['text' => (string) (is_array($o) ? ($o['text'] ?? '') : $o), 'correct' => in_array($i, $correct, true)])->values()->all()
            : [];

        return [
            'id' => (string) $question->id,
            'group_id' => (string) $question->question_group_id,
            'group' => $question->group?->title,
            'text' => $question->text,
            'type' => $this->questionKind($question),
            'marks' => (int) $question->marks,
            'image' => $question->image,
            'options' => $options,
            'actions' => $actions,
        ];
    }
}
