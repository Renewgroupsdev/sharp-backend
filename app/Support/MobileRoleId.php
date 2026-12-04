<?php

namespace App\Support;

use App\Enums\Role;

/**
 * The mobile app puts a role id in every URL (/api/mobile/{role_id}/...). Roles are an enum here, so the id is the 1-based
 * position of the role in App\Enums\Role (super_admin = 1 ... institution = 8). The role key (e.g. "mentor") is accepted too.
 */
final class MobileRoleId
{
    public static function of(Role $role): int
    {
        return array_search($role, Role::cases(), true) + 1;
    }

    public static function resolve(string|int|null $value): ?Role
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return Role::cases()[(int) $value - 1] ?? null;
        }

        return Role::tryFrom(strtolower((string) $value));
    }

    /** @return list<array{id:int,key:string,label:string}> */
    public static function all(): array
    {
        return array_map(fn (Role $r) => [
            'id' => self::of($r),
            'key' => $r->value,
            'label' => ucwords(str_replace('_', ' ', $r->value)),
        ], Role::cases());
    }
}
