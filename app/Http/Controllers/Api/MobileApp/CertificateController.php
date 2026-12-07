<?php

namespace App\Http\Controllers\Api\MobileApp;

use App\Enums\CertificateStatus;
use App\Enums\Role;
use App\Exceptions\MobileApiException;
use App\Models\Certificate;
use App\Models\CertificateSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\CertificateQrService;
use App\Services\CertificateService;
use App\Services\PermissionTree;
use App\Support\CertificateLinks;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Throwable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Certificates (spec 14). Staff, mentors (their own batches) and institutions (their own college) read; only staff decide.
 * "Approve" issues the certificate; a mentor's recommendation is a separate step that the mobile app does not expose.
 */
class CertificateController extends MobileAppController
{
    private const LINK_HOURS = 6;

    public function __construct(
        private readonly CertificateService $certificates,
        private readonly AuditLogger $audit,
        private readonly PermissionTree $tree,
    ) {}

    public function index(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            $this->allowView($actor);
            $this->validate($request, [
                'status' => ['nullable', Rule::in(['all', ...$this->statusKeys()])],
                'course' => ['nullable', 'regex:/^(all|\d+)$/'],
            ], ['status.in' => 'status must be pending, issued, rejected or cancelled.']);

            $all = $this->scoped($actor, ['course_id' => $this->filterValue($request, 'course')]);
            $status = $this->filterValue($request, 'status');
            $this->primeAvatars($all);
            $rows = $all->when($status, fn (Collection $c, $v) => $c->filter(fn (Certificate $x) => $this->key($x) === $v));
            $count = fn (string $s) => $all->filter(fn (Certificate $x) => $this->key($x) === $s)->count();

            $courses = $all->groupBy('course_id')->map(fn (Collection $g) => [$g->first()->course->title, $g->count()])->sortBy(fn (array $o) => $o[0])->all();

            return $this->listResponse(
                $request,
                $rows->map(fn (Certificate $x) => $this->item($actor, $x)),
                ['student_name', 'student_code', 'course', 'number'],
                [
                    $this->stat('total', 'Total', $all->count(), 'certificate', 'blue'),
                    $this->stat('pending', 'Pending', $count('pending'), 'clock', 'amber'),
                    $this->stat('issued', 'Issued', $count('issued'), 'check', 'green'),
                    $this->stat('rejected', 'Rejected', $count('rejected'), 'close', 'red'),
                ],
                [
                    $this->filter('status', 'Status', array_map(fn (string $s) => [ucfirst($s), $count($s)], array_combine($this->statusKeys(), $this->statusKeys())), 'All status', 'filter', 'select', $status),
                    $this->filter('course', 'Course', $courses, 'All courses', 'course', 'select', $this->filterValue($request, 'course')),
                ],
                [],
                ['approve' => $this->canDecide($actor, 'a_certs_list.issue'), 'reject' => $this->canDecide($actor, 'a_certs_list.reject'), 'cancel' => $this->canDecide($actor, 'a_certs_list.cancel'), 'delete' => $this->canDelete($actor)],
            );
        });
    }

    public function show(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->allowView($actor);
            $certificate = $this->find($actor, $id);

            return $this->success([
                'item' => $this->item($actor, $certificate),
                'preview' => $this->preview($certificate),
                'actions' => $this->actions($actor, $certificate),
            ]);
        });
    }

    public function approve(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->allowDecide($actor, 'a_certs_list.issue');
            $data = $this->validate($request, ['override' => ['sometimes', 'boolean']], ['override.boolean' => 'override must be true or false.']);
            $certificate = Certificate::query()->findOrFail($id);

            match ($certificate->status) {
                CertificateStatus::Issued => throw MobileApiException::conflict('This certificate is already approved and issued.'),
                CertificateStatus::Cancelled => throw MobileApiException::conflict('A cancelled certificate cannot be approved again.'),
                default => null,
            };

            $issued = $this->certificates->issue($actor, $certificate, (bool) ($data['override'] ?? false));

            return $this->success(['item' => $this->item($actor, $issued)], 'Certificate approved.');
        });
    }

    public function reject(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->allowDecide($actor, 'a_certs_list.reject');
            $data = $this->validate($request, ['reason' => ['nullable', 'string', 'max:255']]);
            $certificate = Certificate::query()->findOrFail($id);

            match ($certificate->status) {
                CertificateStatus::Issued => throw MobileApiException::conflict('An issued certificate cannot be rejected. Cancel it instead.'),
                CertificateStatus::Cancelled => throw MobileApiException::conflict('A cancelled certificate cannot be rejected.'),
                CertificateStatus::Rejected => throw MobileApiException::conflict('This certificate is already rejected.'),
                default => null,
            };

            $rejected = $this->certificates->reject($actor, $certificate);
            if (! empty($data['reason'])) {
                $this->audit->record($actor, 'Gave a reason for rejecting a certificate', $rejected->student->public_id, $data['reason']);
            }

            return $this->success(['item' => $this->item($actor, $rejected)], 'Certificate rejected.');
        });
    }

    public function cancel(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->allowDecide($actor, 'a_certs_list.cancel');
            $data = $this->validate($request, ['reason' => ['required', 'string', 'min:3', 'max:255']], [
                'reason.required' => 'Say why the certificate is being cancelled.',
                'reason.min' => 'The reason is too short.',
            ]);
            $certificate = Certificate::query()->findOrFail($id);

            if ($certificate->status !== CertificateStatus::Issued) {
                throw MobileApiException::conflict('Only an issued certificate can be cancelled.');
            }

            // A listed reason is stored as is; any other text is kept as the note of an "Other" cancellation.
            $listed = in_array($data['reason'], Certificate::CANCEL_REASONS, true);
            $cancelled = $this->certificates->cancel(
                $actor,
                $certificate,
                $listed ? $data['reason'] : Certificate::OTHER_REASON,
                $listed && $data['reason'] !== Certificate::OTHER_REASON ? null : $data['reason'],
            );

            return $this->success(['item' => $this->item($actor, $cancelled)], 'Certificate cancelled.');
        });
    }


    /**
     * Download link of an issued certificate: a signed link that expires after six hours and opens the certificate as a
     * printable page (A4 landscape, "Save as PDF" from the browser's print dialog). The server has no PDF library.
     */
    public function download(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->read(function () use ($request, $id) {
            $actor = $this->actor($request);
            $this->allowView($actor);
            if (! $this->tree->allows($actor->role->value, 'a_certs_list.download')) {
                throw MobileApiException::forbidden();
            }
            $certificate = $this->find($actor, $id);

            if ($certificate->status !== CertificateStatus::Issued) {
                throw MobileApiException::conflict('Only an issued certificate can be downloaded.');
            }

            $expires = now()->addHours(self::LINK_HOURS);

            return $this->success([
                'url' => URL::temporarySignedRoute('mobile_app.certificate-file', $expires, ['id' => $certificate->id]),
                'file_name' => $certificate->number.'.html',
                'content_type' => 'text/html',
                'expires_at' => $expires->toIso8601String(),
            ]);
        });
    }

    /** The certificate page behind the signed download link (public route: the signature is the permission). */
    public function file(string $id): Response
    {
        try {
            $c = Certificate::with(['student', 'course'])->findOrFail($id);
            if ($c->status !== CertificateStatus::Issued) {
                return response('This certificate is no longer valid.', 410, ['Content-Type' => 'text/plain; charset=utf-8']);
            }

            return response($this->page($c), 200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Content-Disposition' => 'inline; filename="'.$c->number.'.html"',
                'Cache-Control' => 'private, max-age=0',
            ]);
        } catch (Throwable $e) {
            if (! $e instanceof ModelNotFoundException) {
                Log::error('Certificate file failed: '.$e->getMessage());
            }

            return response('Certificate not found.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
    }

    /** The preview image behind the signed `image_url` (public route: the signature is the permission). */
    public function previewFile(string $id): Response
    {
        try {
            $c = Certificate::with(['student', 'course'])->findOrFail($id);
            // The same certificate the list shows: with its live score and design, which the service attaches per student.
            $c = $this->certificates->forStudent($c->student)->firstWhere('id', $c->id) ?? $c;
            $svg = base64_decode(substr($this->preview($c)['image'], strlen('data:image/svg+xml;base64,')));

            return response($svg, 200, ['Content-Type' => 'image/svg+xml; charset=utf-8', 'Cache-Control' => 'private, max-age=300']);
        } catch (Throwable $e) {
            if (! $e instanceof ModelNotFoundException) {
                Log::error('Certificate image failed: '.$e->getMessage());
            }

            return response('Certificate not found.', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }
    }
    /** A complete, self-contained page for one issued certificate. */
    private function page(Certificate $c): string
    {
        $design = $c->design ?? CertificateSetting::current()->design();
        $accent = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($design['accent'] ?? '')) ? $design['accent'] : '#0E7A4E';
        $img = fn (?string $src, string $style) => $src && preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#', $src) ? '<img src="'.$src.'" style="'.$style.'" alt="">' : '';
        $logos = collect($design['logos'] ?? [])->pluck('image')->when(! empty($design['logo_image']), fn ($l) => $l->prepend($design['logo_image']))->filter()->take(4)
            ->map(fn ($src) => $img($src, 'height:56px;margin:0 10px'))->implode('');
        $date = ($c->issue_date ?? $c->issued_at ?? now())->format('d M Y');
        $body = strtr(e($design['body'] ?? ''), [
            '{student}' => e($c->student->name), '{course}' => e($c->course->title), '{score}' => e((string) ($c->score ?? '—')), '{date}' => e($date),
        ]);

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.e($c->number).'</title><style>@page{size:A4 landscape;margin:0}body{margin:0;font-family:Georgia,serif;background:#fff;color:#222}'
            .'.sheet{box-sizing:border-box;width:297mm;min-height:210mm;margin:auto;padding:18mm;border:8px double '.$accent.';text-align:center;position:relative}'
            .'h1{color:'.$accent.';font-size:44px;margin:12px 0}.body{font-size:20px;line-height:1.6;margin:28px auto;max-width:200mm}'
            .'.sign{margin-top:36px}.meta{position:absolute;bottom:14mm;left:18mm;right:18mm;display:flex;justify-content:space-between;font:12px sans-serif;color:#555}'
            .'@media screen and (max-width:900px){.sheet{width:auto;min-height:0;padding:20px}h1{font-size:30px}.body{font-size:16px}.meta{position:static;display:block;margin-top:20px}}</style></head><body>'
            .'<div class="sheet"><div>'.$logos.'</div><h1>'.e($design['title'] ?? 'Certificate').'</h1><div class="body">'.$body.'</div>'
            .'<div class="sign">'.$img($design['signature_image'] ?? null, 'height:60px').'<div><b>'.e($design['signature_name'] ?? '').'</b></div><div>'.e($design['signature_role'] ?? '').'</div></div>'
            .'<div class="meta"><span>Certificate no. '.e($c->number).'</span><span>Verify: '.e(CertificateLinks::verify($c->number)).'</span></div></div></body></html>';
    }

    /** The mentor's recommendation: approve it, or return it with a note. It never issues anything; staff do that. */
    public function review(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            if (! $actor->hasRole(Role::SuperAdmin, Role::Admin, Role::Mentor)) {
                throw MobileApiException::forbidden();
            }
            $data = $this->validate($request, [
                'decision' => ['required', Rule::in(['approved', 'returned'])],
                'note' => [Rule::requiredIf($request->input('decision') === 'returned'), 'nullable', 'string', 'min:3', 'max:255'],
            ], ['decision.in' => 'decision must be approved or returned.', 'note.required' => 'Say why you are returning it.']);
            $certificate = Certificate::query()->findOrFail($id);

            if ($certificate->status !== CertificateStatus::Pending) {
                throw MobileApiException::conflict('Only a certificate that is still pending can be reviewed.');
            }

            $reviewed = $this->certificates->review($actor, $certificate, $data['decision'], $data['note'] ?? null);

            return $this->success(['item' => $this->item($actor, $reviewed)], $data['decision'] === 'approved' ? 'Approved.' : 'Returned.');
        });
    }

    /**
     * The signed-in student's certificates, one card per course (the student page of the web portal): the certificate if there is
     * one, how far the course is, the course QR, and the note shown for a certificate that is not issued.
     */
    public function mine(Request $request, string $role_id): JsonResponse
    {
        return $this->read(function () use ($request) {
            $actor = $this->actor($request);
            if ($actor->role !== Role::Student) {
                throw MobileApiException::forbidden('Only a student has certificates of their own.');
            }

            $certs = $this->certificates->forStudent($actor);
            $this->primeAvatars($certs);
            $qrs = collect(app(CertificateQrService::class)->forStudent($actor));
            $pick = fn (int $courseId) => $certs->first(fn (Certificate $c) => $c->course_id === $courseId && $c->status === CertificateStatus::Issued)
                ?? $certs->first(fn (Certificate $c) => $c->course_id === $courseId);

            $card = function (int $courseId, string $course, ?array $qr, int $progress, bool $done) use ($actor, $pick) {
                $cert = $pick($courseId);

                return [
                    'course_id' => (string) $courseId,
                    'course' => $course,
                    'progress' => $progress,
                    'done' => $done,
                    'status' => $cert ? ['text' => $cert->status->value, 'tone' => match ($cert->status) {
                        CertificateStatus::Issued => 'green', CertificateStatus::Pending => 'amber', default => 'grey',
                    }] : ['text' => 'Not issued', 'tone' => ''],
                    'note' => $cert ? (self::STUDENT_NOTES[$cert->status->value] ?? '') : '',
                    'certificate' => $cert ? $this->item($actor, $cert) : null,
                    'qr' => $qr ? [
                        'token' => $qr['token'],
                        'url' => CertificateLinks::scan($qr['token']),
                        'status' => $qr['status'],
                        'status_label' => match ($qr['status']) {
                            'issued' => 'Certificate issued', 'completed' => 'Completed · awaiting verification',
                            'cancelled' => 'Certificate cancelled', default => 'In progress · '.$qr['progress'].'%',
                        },
                        'number' => $qr['number'],
                        'issued_at' => $qr['issued_at'] ? \Illuminate\Support\Carbon::parse($qr['issued_at'])->toIso8601String() : null,
                    ] : null,
                ];
            };

            $items = $qrs->map(fn (array $q) => $card((int) $q['course_id'], $q['course'], $q, (int) $q['progress'], $q['status'] !== 'in_progress'));
            $seen = $qrs->pluck('course_id')->map(fn ($i) => (int) $i)->all();
            $extra = $certs->filter(fn (Certificate $c) => ! in_array($c->course_id, $seen, true) && $pick($c->course_id)?->is($c))
                ->map(fn (Certificate $c) => $card($c->course_id, $c->course->title, null, 100, true));

            return $this->success([
                'items' => $items->concat($extra)->values()->all(),
                'stats' => [$this->stat('issued', 'Issued', $certs->where('status', CertificateStatus::Issued)->count(), 'check', 'green')],
            ]);
        });
    }

    private const STUDENT_NOTES = [
        'Pending' => 'In review. Your certificate is issued once the programme office approves it.',
        'Rejected' => 'This certificate was not issued. Contact the programme office if you think this is a mistake.',
        'Cancelled' => 'This certificate was cancelled and no longer verifies as valid. Contact the programme office.',
    ];

    /** @var array<int, ?string> user id => picture path, loaded once for a whole list */
    private array $avatars = [];

    /** One query for every student's picture on the list (the certificate's own student relation does not carry it). */
    private function primeAvatars(Collection $certificates): void
    {
        $ids = $certificates->pluck('user_id')->unique()->diff(array_keys($this->avatars))->values()->all();
        if ($ids) {
            foreach (DB::table('users')->whereIn('id', $ids)->pluck('avatar_url', 'id') as $uid => $path) {
                $this->avatars[(int) $uid] = $path;
            }
            foreach ($ids as $uid) {
                $this->avatars[(int) $uid] ??= null;
            }
        }
    }

    /**
     * What the web portal's certificate list shows beyond the basics: the student's photo, org and batch, the marks line, the
     * "below min / override / edited" flags, who reviewed it, and why a cancelled one was cancelled. Students do not get the
     * eligibility or mentor fields, as on the web.
     */
    private function webColumns(User $actor, Certificate $c): array
    {
        $this->primeAvatars(collect([$c]));
        $m = $c->getAttribute('metrics') ?? [];
        $issued = $c->issued_at !== null;
        $score = $issued ? $c->score : ($m['score'] ?? null);
        $attendance = $issued ? $c->attendance : ($m['attendance'] ?? null);
        $pct = fn (?int $v) => $v === null ? '—' : $v.'%';
        $edited = $c->score_override !== null || $c->design_override !== null || $c->issue_date !== null || $c->min_attendance_override !== null;
        $below = $m && ! ($m['ok'] ?? true) && $c->status === CertificateStatus::Pending;

        $out = [
            'course_id' => (string) $c->course_id,
            'org' => $c->student->org,
            'batch' => $c->student->batch?->name,
            'photo' => \App\Support\AvatarStore::url($this->avatars[$c->user_id] ?? null),
            'marks' => $pct($score).' · '.$pct($attendance)
                .($edited && ! $issued ? ' · edited' : '')
                .($c->eligibility_override ? ' · override' : ($below ? ' · below min' : '')),
            'issue_date' => $c->issue_date?->toDateString(),
            'cancelled_on' => $c->cancelled_at?->toIso8601String(),
            'cancel_reason' => $c->cancel_reason,
            'cancel_note' => $c->cancel_note,
            'qr_token' => $c->number ? app(CertificateQrService::class)->tokenFor($c->user_id, $c->course_id) : null,
        ];
        if ($actor->role === Role::Student) {
            return $out;
        }

        return $out + [
            'eligibility' => $m ? ['ok' => (bool) $m['ok'], 'min_attendance' => $m['min_attendance'], 'min_score' => $m['min_score']] : null,
            'override' => (bool) $c->eligibility_override,
            'score_live' => $c->getAttribute('score_live'),
            'edited' => $edited,
            'mentor' => [
                'decision' => $c->mentor_decision,
                'note' => $c->mentor_note,
                'by' => $c->mentorReviewer?->name,
                'at' => $c->mentor_reviewed_at?->toIso8601String(),
            ],
        ];
    }
    public function destroy(Request $request, string $role_id, string $id): JsonResponse
    {
        return $this->write(function () use ($request, $id) {
            $actor = $this->actor($request);
            if (! $this->canDelete($actor)) {
                throw MobileApiException::forbidden();
            }
            $certificate = Certificate::query()->findOrFail($id);

            if ($certificate->status === CertificateStatus::Issued) {
                throw MobileApiException::conflict('An issued certificate cannot be deleted. Cancel it first.');
            }

            $this->certificates->delete($actor, $certificate);

            return $this->deleted($id, 'Certificate deleted.');
        });
    }

    // ---- helpers ------------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function statusKeys(): array
    {
        return array_map(fn (CertificateStatus $s) => strtolower($s->value), CertificateStatus::cases());
    }

    private function key(Certificate $c): string
    {
        return strtolower($c->status->value);
    }

    private function allowView(User $user): void
    {
        if (! $user->hasRole(Role::SuperAdmin, Role::Admin, Role::Ob, Role::Mentor, Role::Institution, Role::Student) || ! $this->tree->allows($user->role->value, 'a_certs_list')) {
            throw MobileApiException::forbidden();
        }
    }

    /** Issuing, rejecting and cancelling are for staff who hold the slug. */
    private function canDecide(User $user, string $slug): bool
    {
        return $user->hasRole(...Role::staff()) && $this->tree->allows($user->role->value, $slug);
    }

    private function allowDecide(User $user, string $slug): void
    {
        if (! $this->canDecide($user, $slug)) {
            throw MobileApiException::forbidden();
        }
    }

    /** Deleting a certificate that is not issued discards a decision, so it needs the reject permission. */
    private function canDelete(User $user): bool
    {
        return $this->canDecide($user, 'a_certs_list.reject');
    }

    /** The certificates the caller may see: a student's own, a mentor's batches, an institution's college, everything for staff. */
    private function scoped(User $actor, array $filters): Collection
    {
        if ($actor->role === Role::Student) {
            return $this->certificates->forStudent($actor)
                ->when(! empty($filters['course_id']), fn (Collection $c) => $c->where('course_id', (int) $filters['course_id']))->values();
        }

        return $this->certificates->list($actor, $filters);
    }

    /** One certificate inside the caller's scope (a mentor's batches, an institution's college); outside it is a 404. */
    private function find(User $actor, string $id): Certificate
    {
        return $this->scoped($actor, [])->firstWhere('id', (int) $id)
            ?? throw MobileApiException::notFound('Certificate not found.');
    }

    /** @return list<string> */
    private function actions(User $actor, Certificate $c): array
    {
        return match ($c->status) {
            CertificateStatus::Pending => array_values(array_filter([
                'preview',
                $this->canDecide($actor, 'a_certs_list.issue') ? 'approve' : null,
                $this->canDecide($actor, 'a_certs_list.reject') ? 'reject' : null,
                $this->canDelete($actor) ? 'delete' : null,
            ])),
            CertificateStatus::Issued => array_values(array_filter([
                'view',
                $this->tree->allows($actor->role->value, 'a_certs_list.download') ? 'download' : null,
                $this->canDecide($actor, 'a_certs_list.cancel') ? 'cancel' : null,
            ])),
            CertificateStatus::Rejected => array_values(array_filter([
                'preview',
                $this->canDecide($actor, 'a_certs_list.issue') ? 'approve' : null,
                $this->canDelete($actor) ? 'delete' : null,
            ])),
            default => array_values(array_filter(['view', $this->canDelete($actor) ? 'delete' : null])),
        };
    }

    private function item(User $actor, Certificate $c): array
    {
        $metrics = $c->getAttribute('metrics') ?? [];
        $issued = $c->issued_at !== null;

        return [
            'id' => (string) $c->id,
            'student_name' => $c->student->name,
            'student_code' => $c->student->public_id,
            'course' => $c->course->title,
            'score' => $issued ? $c->score : ($metrics['score'] ?? null),
            'attendance' => $issued ? $c->attendance : ($metrics['attendance'] ?? null),
            'note' => $c->cancel_note ?? $c->cancel_reason ?? $c->mentor_note,
            'status' => $this->key($c),
            'status_label' => $c->status->value,
            'number' => $c->number,
            'issued_on' => $c->issued_at?->toDateString(),
            'preview' => $this->preview($c, false),
            'actions' => $this->actions($actor, $c),
        ] + $this->webColumns($actor, $c);
    }

    /** The certificate wording with its placeholders filled, and the text its QR code holds. */
    private function preview(Certificate $c, bool $inline = true): array
    {
        $design = $c->design ?? $c->getAttribute('live_design') ?? CertificateSetting::current()->design();
        $score = $c->issued_at ? $c->score : ($c->getAttribute('metrics')['score'] ?? null);
        $date = ($c->issue_date ?? $c->issued_at ?? now())->format('d M Y');
        $body = strtr(e($design['body'] ?? ''), [
            '{student}' => e($c->student->name),
            '{course}' => e($c->course->title),
            '{score}' => e((string) ($score ?? '—')),
            '{date}' => e($date),
        ]);
        $accent = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($design['accent'] ?? '')) ? $design['accent'] : '#0E7A4E';

        return [
            'html' => '<div class="certificate" style="border:4px solid '.$accent.';padding:24px;text-align:center">'
                .'<h1 style="color:'.$accent.'">'.e($design['title'] ?? 'Certificate').'</h1>'
                .'<p>'.$body.'</p>'
                .($c->number ? '<p>No. '.e($c->number).'</p>' : '')
                .'<p>'.e($design['signature_name'] ?? '').'<br>'.e($design['signature_role'] ?? '').'</p></div>',
            // The certificate as an image (SVG, A4 landscape) the app can show directly as an <Image> source.
            'image_url' => URL::temporarySignedRoute('mobile_app.certificate-image', now()->addHours(self::LINK_HOURS), ['id' => $c->id]),
        ] + ($inline ? ['image' => 'data:image/svg+xml;base64,'.base64_encode(\App\Support\CertificateImage::svg($c, $design))] : []) + [
            // Like the web portal: the QR opens the certificate page by its token, and falls back to the check-by-number page.
            'qr' => ['text' => $c->number ? CertificateLinks::scan(app(\App\Services\CertificateQrService::class)->tokenFor($c->user_id, $c->course_id)) : null],
        ];
    }

    private function verifyUrl(Certificate $c): string
    {
        return \App\Support\CertificateLinks::verify($c->number);
    }
}
