<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\ApiController;
use App\Models\BrandingSetting;
use App\Services\AuditLogger;
use App\Services\PermissionTree;
use App\Support\BrandStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The system logo and favicon. Anyone (even before sign-in) reads them; only an admin changes them. */
class BrandingController extends ApiController
{
    public function __construct(private readonly AuditLogger $audit, private readonly PermissionTree $permissions) {}

    public function show(): JsonResponse
    {
        return $this->ok(['branding' => BrandingSetting::current()->present()]);
    }

    /**
     * Per image: a data URL replaces it, `remove_*` goes back to the built-in one, and leaving it out keeps what is there.
     */
    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'logo' => ['sometimes', 'nullable', 'string', 'max:800000'],
            'favicon' => ['sometimes', 'nullable', 'string', 'max:200000'],
            'remove_logo' => ['sometimes', 'boolean'],
            'remove_favicon' => ['sometimes', 'boolean'],
        ]);

        $row = BrandingSetting::current();
        $old = [];
        $changed = [];
        foreach (['logo', 'favicon'] as $kind) {
            $column = $kind.'_path';
            $touched = ! empty($data['remove_'.$kind]) || ! empty($data[$kind]);
            // Each image is its own grant on Roles & Permissions.
            if ($touched && ! $this->permissions->allows($request->user()->role->value, 'a_settings_brand.'.$kind)) {
                abort(403, 'You do not have permission to change the '.$kind.'.');
            }
            if (! empty($data['remove_'.$kind])) {
                $old[] = $row->{$column};
                $row->{$column} = null;
                $changed[] = $kind.' reset';
            } elseif (! empty($data[$kind])) {
                $old[] = $row->{$column};
                $row->{$column} = BrandStore::save($kind, $data[$kind]);
                $changed[] = $kind.' replaced';
            }
        }

        if ($changed) {
            $row->updated_by = $request->user()->id;
            $row->touch(); // new version, so browsers fetch the new image
            $row->save();
            array_map([BrandStore::class, 'delete'], $old);
            $this->audit->record($request->user(), 'Updated system branding', null, implode(', ', $changed));
        }

        return $this->ok(['branding' => $row->refresh()->present()]);
    }
}
