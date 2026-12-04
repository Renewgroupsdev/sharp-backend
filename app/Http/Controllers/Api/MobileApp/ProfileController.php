<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Support\MobileSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProfileController extends MobileAppController
{
    public function show(Request $request): JsonResponse
    {
        return $this->read(function () use ($request) {
            $user = $this->actor($request)->load(['college:id,name', 'batch:id,name']);
            $base = MobileSession::user($user);

            return $this->success(['user' => [
                'id' => $base['id'],
                'emp_code' => $user->public_id,
                'name' => $user->name,
                'role_name' => $base['role_name'],
                'email' => $user->email,
                'phone' => $user->mobile,
                'designation' => $base['role_name'],
                'department' => $user->org,
                'branch' => $user->college ? ['id' => (string) $user->college->id, 'name' => $user->college->name] : null,
                'join_date' => $user->created_at?->toDateString(),
                'avatar' => $base['avatar'],
            ]]);
        });
    }
}
