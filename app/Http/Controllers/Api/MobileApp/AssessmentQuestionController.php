<?php

namespace App\Http\Controllers\Api\MobileApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssessmentQuestionController extends QuestionKindController
{
    protected function groupType(): string
    {
        return 'assessment';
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
