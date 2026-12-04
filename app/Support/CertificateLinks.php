<?php

namespace App\Support;

use App\Models\User;
use App\Services\CertificateQrService;

/**
 * The links a certificate QR code opens, built the way the web portal builds them (certificate-render.util.ts / certificate.model.ts):
 *   scan    {frontend}/certificate/{qr_token}   the page a QR opens; shows the certificate and its live status
 *   verify  {frontend}/verify/{number}          the public check by certificate number
 * `frontend` is config('sharp.frontend_url') (SHARP_FRONTEND_URL), the portal's own address.
 */
final class CertificateLinks
{
    public static function verify(string $number): string
    {
        return config('sharp.frontend_url').'/verify/'.rawurlencode($number);
    }

    public static function scan(string $token): string
    {
        return config('sharp.frontend_url').'/certificate/'.rawurlencode($token);
    }

    /** One scan link per course of the student (shows the certificate once the course is done, otherwise the progress). */
    public static function forStudent(User $student): array
    {
        return array_map(fn (array $c) => [
            'course_id' => (string) $c['course_id'], 'course' => $c['course'], 'text' => self::scan($c['token']),
        ], app(CertificateQrService::class)->forStudent($student));
    }
}
