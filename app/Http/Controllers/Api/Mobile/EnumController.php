<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Enums\AttendanceStatus;
use App\Enums\CollegeStatus;
use App\Enums\ModerationAction;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Http\Controllers\Api\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Read-only lookup lists so clients never hard-code enum values. */
class EnumController extends ApiController
{
    /** @var array<string, class-string<\BackedEnum>> */
    private const ENUMS = [
        'roles' => Role::class,
        'user-statuses' => UserStatus::class,
        'college-statuses' => CollegeStatus::class,
        'attendance-statuses' => AttendanceStatus::class,
        'moderation-actions' => ModerationAction::class,
    ];
    // {enum} names are roles, user-statuses, college-statuses, attendance-statuses, moderation-actions
    public function index(Request $request): JsonResponse
    {
        return $this->ok(['enums' => array_map(fn (string $enum) => $this->options($enum, $request), self::ENUMS)]);
    }

    public function show(Request $request, string $enum): JsonResponse
    {
        abort_unless(isset(self::ENUMS[$enum]), 404, 'Unknown enum.');

        return $this->ok(['options' => $this->options(self::ENUMS[$enum], $request)]);
    }

    /** @param class-string<\BackedEnum> $enum The role list leaves out Super Admin unless the caller is one. */
    private function options(string $enum, Request $request): array
    {
        $cases = $enum === Role::class && ! Role::seesSuperAdmin($request->user())
            ? array_filter($enum::cases(), fn (Role $r) => $r !== Role::SuperAdmin)
            : $enum::cases();

        return array_values(array_map(fn (\BackedEnum $case) => [
            'value' => $case->value,
            'label' => Str::headline($case->name),
        ], $cases));
    }
}
