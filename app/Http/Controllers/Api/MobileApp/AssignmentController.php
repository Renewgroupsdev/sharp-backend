<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\AssessmentType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssignmentController extends AssessmentKindController
{
    protected function type(): AssessmentType
    {
        return AssessmentType::Assignment;
    }

    protected function noun(): string
    {
        return 'assignment';
    }

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            return $this->listKind($request);
        });
    }

    public function show(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            return $this->showKind($request, $id);
        });
    }

    public function download(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            return $this->downloadKind($request, $id);
        });
    }

    public function settings(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            return $this->settingsKind($request, $id);
        });
    }

    public function updateSettings(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            return $this->updateSettingsKind($request, $id);
        });
    }

    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            return $this->destroyKind($request, $id);
        });
    }
}
