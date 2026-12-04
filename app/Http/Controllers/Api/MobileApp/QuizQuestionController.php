<?php

namespace App\Http\Controllers\Api\MobileApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuizQuestionController extends QuestionKindController
{
    protected function groupType(): string
    {
        return 'quiz';
    }

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            return $this->listQuestions($request);
        });
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            return $this->destroyQuestion($request, $id);
        });
    }
}
