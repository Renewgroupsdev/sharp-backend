<?php

namespace App\Http\Controllers\Api\Web;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\UpdateCertificateSettingsRequest;
use App\Models\CertificateSetting;
use App\Services\AuditLogger;
use App\Services\PermissionTree;
use Illuminate\Http\JsonResponse;

/** Programme-wide certificate settings: template, numbering, minimum attendance and score. Writes are staff-only by route. */
class CertificateSettingsController extends ApiController
{
    public function __construct(private readonly AuditLogger $audit, private readonly PermissionTree $permissions) {}

    public function show(): JsonResponse
    {
        return $this->ok(['settings' => $this->payload(CertificateSetting::current())]);
    }

    public function update(UpdateCertificateSettingsRequest $request): JsonResponse
    {
        $data = $request->validated();
        $settings = CertificateSetting::current();
        $this->guardGroups($request->user()->role->value, $data, $settings);

        if (($data['remove_signature_image'] ?? false) === true) {
            $data['signature_image'] = null;
        } elseif (empty($data['signature_image'])) {
            unset($data['signature_image']); // not sent: keep the current signature
        }
        unset($data['remove_signature_image']);

        $settings->update($data + ['updated_by' => $request->user()->id]);
        $this->audit->record($request->user(), 'Updated certificate settings', null, "{$settings->template} · min attendance {$settings->min_attendance}% · min score {$settings->min_score}%");

        return $this->ok(['settings' => $this->payload($settings->refresh())]);
    }

    /** Each group of fields is its own grant on Roles & Permissions: a changed value in a group the role lacks is refused. */
    private function guardGroups(string $role, array $data, CertificateSetting $current): void
    {
        $groups = [
            'a_certs_design.edit' => ['template', 'accent'],
            'a_certs_wording.edit' => ['type', 'title', 'body'],
            'a_certs_logos.edit' => ['show_logo', 'logo_position', 'logo_image', 'logos'],
            'a_certs_sign.edit' => ['signature_name', 'signature_role', 'signature_image'],
            'a_certs_extras.edit' => ['show_profile', 'profile_position', 'profile_shape', 'show_qr'],
            'a_certs_numbering.prefix' => ['prefix'],
            'a_certs_numbering.eligibility' => ['min_attendance', 'min_score'],
        ];
        $now = $this->payload($current);
        $norm = static fn ($v) => is_array($v) ? json_encode($v) : (is_bool($v) ? (int) $v : (string) $v);
        foreach ($groups as $slug => $fields) {
            if ($this->permissions->allows($role, $slug)) {
                continue;
            }
            foreach ($fields as $f) {
                if (! array_key_exists($f, $data) || ($f === 'signature_image' && empty($data[$f]))) {
                    continue; // not sent, or signature not sent (kept as is)
                }
                if ($norm($data[$f]) !== $norm($now[$f] ?? null)) {
                    abort(403, 'You do not have permission to change this part of the certificate settings.');
                }
            }
        }
        if (($data['remove_signature_image'] ?? false) === true && ! $this->permissions->allows($role, 'a_certs_sign.edit')) {
            abort(403, 'You do not have permission to change the signature.');
        }
    }

    /** @return array<string, mixed> */
    private function payload(CertificateSetting $s): array
    {
        return $s->design() + ['prefix' => $s->prefix, 'min_attendance' => $s->min_attendance, 'min_score' => $s->min_score];
    }
}
