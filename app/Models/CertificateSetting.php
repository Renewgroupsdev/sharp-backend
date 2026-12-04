<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** The single row of programme-wide certificate settings: what a certificate looks like and who is eligible. */
class CertificateSetting extends Model
{
    public const TEMPLATES = ['Classic', 'Modern', 'Minimal', 'Elegant', 'Corporate', 'Royal'];

    public const LOGO_POSITIONS = ['left', 'center', 'right'];

    public const PROFILE_POSITIONS = ['top-left', 'top-center', 'top-right', 'left', 'center', 'right'];

    public const PROFILE_SHAPES = ['round', 'square'];

    public const TYPES = ['Completion', 'Participation', 'Achievement', 'Merit'];

    public const DEFAULT_BODY = 'This is to certify that {student} has successfully completed the course “{course}” with a score of {score}% on {date}.';

    protected $fillable = [
        'template', 'type', 'title', 'body', 'accent', 'prefix', 'min_attendance', 'min_score', 'show_profile', 'profile_position', 'profile_shape', 'show_qr', 'show_logo', 'logo_position', 'logo_image', 'logos',
        'signature_name', 'signature_role', 'signature_image', 'updated_by',
    ];

    protected function casts(): array
    {
        return ['min_attendance' => 'integer', 'min_score' => 'integer', 'show_profile' => 'boolean', 'show_qr' => 'boolean', 'show_logo' => 'boolean', 'logos' => 'array'];
    }

    public static function current(): self
    {
        return static::query()->orderBy('id')->first()
            ?? static::create(['body' => self::DEFAULT_BODY, 'signature_name' => 'K. Ramesh', 'signature_role' => 'Programme Administrator'])->refresh(); // refresh: pick up the column defaults
    }

    /** Every artwork field: copied onto a certificate, saved in a template, and the only design keys accepted from a request. */
    public const DESIGN_FIELDS = [
        'template', 'type', 'title', 'body', 'accent', 'show_profile', 'profile_position', 'profile_shape', 'show_qr',
        'show_logo', 'logo_position', 'logo_image', 'logos', 'signature_name', 'signature_role', 'signature_image',
    ];

    private const IMAGE_RULE = 'regex:/^data:image\/(png|jpeg);base64,[A-Za-z0-9+\/=]+$/';

    /**
     * Validation for the artwork fields that every form shares (everything except the required text and toggles, which
     * differ per form). `$prefix` is '' for the settings and 'design.' for a template or a single certificate.
     * Images are PNG / JPEG only (an SVG could carry script) and about 150 KB once encoded.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function designRules(string $prefix = ''): array
    {
        $image = ['string', 'max:200000', self::IMAGE_RULE];

        return [
            $prefix.'accent' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            $prefix.'profile_position' => ['sometimes', Rule::in(self::PROFILE_POSITIONS)],
            $prefix.'profile_shape' => ['sometimes', Rule::in(self::PROFILE_SHAPES)],
            $prefix.'show_logo' => ['sometimes', 'boolean'],
            $prefix.'logo_position' => ['sometimes', Rule::in(self::LOGO_POSITIONS)],
            $prefix.'logo_image' => ['sometimes', 'nullable', ...$image],
            $prefix.'logos' => ['sometimes', 'array', 'max:4'],
            $prefix.'logos.*.image' => ['required', ...$image],
            $prefix.'logos.*.position' => ['required', Rule::in(self::LOGO_POSITIONS)],
            $prefix.'signature_name' => ['nullable', 'string', 'max:80'],
            $prefix.'signature_role' => ['nullable', 'string', 'max:80'],
            $prefix.'signature_image' => ['nullable', ...$image],
        ];
    }

    /** The artwork fields. An issued certificate keeps a copy of these, so later edits never change it. */
    public function design(): array
    {
        return [
            'template' => $this->template, 'type' => $this->type, 'title' => $this->title, 'body' => $this->body, 'accent' => $this->accent,
            'show_profile' => $this->show_profile, 'profile_position' => $this->profile_position, 'profile_shape' => $this->profile_shape, 'show_qr' => $this->show_qr, 'show_logo' => $this->show_logo, 'logo_position' => $this->logo_position, 'logo_image' => $this->logo_image, 'logos' => $this->logos ?? [],
            'signature_name' => $this->signature_name, 'signature_role' => $this->signature_role, 'signature_image' => $this->signature_image,
        ];
    }
}
