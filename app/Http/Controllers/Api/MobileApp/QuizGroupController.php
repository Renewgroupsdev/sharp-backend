<?php

namespace App\Http\Controllers\Api\MobileApp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuizGroupController extends GroupKindController
{
    protected function groupType(): string
    {
        return 'quiz';
    }

    protected function usedByNoun(): string
    {
        return 'quiz';
    }

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            return $this->listGroups($request);
        });
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            return $this->destroyGroup($request, $id);
        });
    }
}
