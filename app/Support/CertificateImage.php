<?php

namespace App\Support;

use App\Models\BrandingSetting;
use App\Models\Certificate;
use App\Services\CertificateQrService;
use Illuminate\Support\Facades\Storage;

/**
 * The certificate as an SVG, laid out like the web portal's artwork (certificate-render.util.ts): the six templates, the logo row
 * with the student's photo, type, title, name, wording with the bold name, then number, QR and signature. Coordinates are in the
 * portal's 760 px wide card (A4 landscape), so its font sizes carry over unchanged.
 */
final class CertificateImage
{
    private const W = 760;

    private const H = 537;

    private const SANS = "'Segoe UI',Arial,Helvetica,sans-serif";

    private const SERIF = "Georgia,'Times New Roman',serif";

    private const DATA_IMAGE = '#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#';

    public static function svg(Certificate $c, array $design): string
    {
        $t = in_array($design['template'] ?? '', ['Classic', 'Modern', 'Minimal', 'Elegant', 'Corporate', 'Royal'], true) ? $design['template'] : 'Classic';
        $hasAccent = preg_match('/^#[0-9a-f]{6}$/i', (string) ($design['accent'] ?? '')) === 1;
        $accent = $hasAccent ? $design['accent'] : '#0E7A4E';
        $royal = $t === 'Royal';
        $left = $t === 'Modern';
        $sans = in_array($t, ['Modern', 'Minimal', 'Corporate'], true);
        $font = $sans ? self::SANS : self::SERIF;
        $ink = $royal ? '#ffffff' : '#1a2520';
        $muted = $royal ? '#ffffff' : '#6c7a72';
        $titleColor = $royal ? '#ffffff' : ($hasAccent ? $accent : '#0A5B39');
        $gold = '#B8912F';

        [$frame, $x0, $x1, $y0, $y1] = self::frame($t, $accent);
        $w = $x1 - $x0;
        $cx = $left ? $x0 : ($x0 + $x1) / 2;
        $anchor = $left ? 'start' : 'middle';
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $score = $c->issued_at ? $c->score : ($c->getAttribute('metrics')['score'] ?? null);
        $date = ($c->issued_at ?? $c->issue_date ?? now())->format('d M Y');
        $no = $c->number ?? '(assigned on issue)';
        $name = $c->student->name;

        $out = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="'.(self::W * 2).'" height="'.(self::H * 2).'" viewBox="0 0 '.self::W.' '.self::H.'">'
            .'<rect width="'.self::W.'" height="'.self::H.'" fill="'.($royal ? $accent : ($t === 'Elegant' ? '#fffdf6' : '#ffffff')).'"/>'.$frame;

        // ---- block 1: logo row, type, title ------------------------------------------------------------------------
        $y = $y0;
        $marks = self::logos($c, $design);
        $photo = self::photo($c, $design);
        $pos = $design['profile_position'] ?? 'center';
        $onTop = $photo !== null && str_starts_with($pos, 'top-');
        $side = str_ends_with($pos, 'left') ? 'left' : (str_ends_with($pos, 'right') ? 'right' : 'center');
        if ($marks || $onTop) {
            $out .= self::logoRow($marks, $onTop ? $photo : null, $side, $x0, $w, $y, $royal, $accent, $design);
            $y += 80;
        }
        $type = mb_strtoupper((string) ($design['type'] ?? ''));
        $out .= '<text x="'.$cx.'" y="'.($y + 10).'" text-anchor="'.$anchor.'" font-family="'.$font.'" font-size="11" letter-spacing="'.($t === 'Elegant' ? 3.3 : 2.2).'" font-weight="'.($t === 'Corporate' ? 600 : 400).'" fill="'.($t === 'Elegant' ? $gold : $muted).'"'.($royal ? ' opacity=".85"' : '').'>'.$e($type).'</text>';
        $title = (string) ($design['title'] ?? 'Certificate');
        $h1 = match ($t) { 'Elegant' => 36, 'Corporate' => 26, default => 30 };
        if ($t === 'Corporate') {
            $title = mb_strtoupper($title);
        }
        $out .= '<text x="'.$cx.'" y="'.($y + 14 + $h1 * 0.9).'" text-anchor="'.$anchor.'" font-family="'.$font.'" font-size="'.$h1.'" font-weight="'.($t === 'Elegant' ? 400 : 700).'"'.($t === 'Elegant' ? ' font-style="italic"' : '').' letter-spacing="'.($t === 'Corporate' ? 3.1 : 1.2).'" fill="'.$titleColor.'">'.$e($title).'</text>';
        $block1Bottom = $y + 14 + $h1 * 1.25;

        // ---- footer: number, QR, signature --------------------------------------------------------------------------
        $footTop = $y1 - 70;
        $out .= self::footer($c, $design, $no, $date, $x0, $x1, $y1, $ink, $muted, $royal, $accent, $font);

        // ---- block 2: photo (when not in the logo row), name, wording -----------------------------------------------
        $nameSize = $royal ? 38 : 34;
        $bodySize = 14;
        $lines = self::wrap(self::fill((string) ($design['body'] ?? ''), $name, $c->course->title, $score === null ? '—' : (string) $score, $date, $no), (int) floor($w * 0.8 / ($bodySize * 0.5)));
        $photoH = ($photo !== null && ! $onTop) ? 70 : 0;
        $h2 = $photoH + 53 + count($lines) * 22.4;
        $top2 = $block1Bottom + max(0, ($footTop - $block1Bottom - $h2) / 2);
        if ($photoH) {
            $px = $side === 'left' ? $x0 : ($side === 'right' ? $x1 - 64 : $cx - 32);
            $out .= self::photoSvg($photo, $px, $top2, $design, $accent, $royal, 'p'.$c->id);
        }
        $ny = $top2 + $photoH + $nameSize * 0.85 + 6;
        $nameStyle = ($t === 'Elegant' ? ' font-style="italic"' : '').' font-weight="'.($t === 'Corporate' ? 600 : 700).'"';
        $out .= '<text x="'.$cx.'" y="'.$ny.'" text-anchor="'.$anchor.'" font-family="'.$font.'" font-size="'.$nameSize.'"'.$nameStyle.' fill="'.$ink.'">'.$e($name).'</text>';
        $nameW = mb_strlen($name) * $nameSize * 0.54;
        if ($t === 'Elegant' || $t === 'Corporate') {
            $ux = $left ? $x0 : $cx - $nameW / 2;
            $out .= '<rect x="'.($ux - ($t === 'Elegant' ? 24 : 0)).'" y="'.($ny + 6).'" width="'.($nameW + ($t === 'Elegant' ? 48 : 0)).'" height="'.($t === 'Elegant' ? 1 : 3).'" fill="'.($t === 'Elegant' ? $gold : $accent).'"/>';
        }
        $by = $ny + 26;
        foreach ($lines as $i => $runs) {
            $out .= '<text x="'.($left ? $x0 : $cx).'" y="'.($by + $i * 22.4).'" text-anchor="'.$anchor.'" xml:space="preserve" font-family="'.$font.'" font-size="'.$bodySize.'" fill="'.$ink.'">';
            foreach ($runs as [$text, $bold]) {
                $out .= $bold ? '<tspan font-weight="bold">'.$e($text).'</tspan>' : $e($text);
            }
            $out .= '</text>';
        }

        return $out.'</svg>';
    }

    /** @return array{0: string, 1: float, 2: float, 3: float, 4: float} frame markup and the content box */
    private static function frame(string $t, string $accent): array
    {
        $w = self::W;
        $h = self::H;
        [$padX, $padY] = match ($t) { 'Elegant', 'Royal' => [$w * 0.09, $w * 0.07], 'Corporate' => [$w * 0.08, $w * 0.05], default => [$w * 0.08, $w * 0.06] };
        $rect = fn ($inset, $sw, $stroke, $extra = '') => '<rect x="'.($inset).'" y="'.($inset).'" width="'.($w - 2 * $inset).'" height="'.($h - 2 * $inset).'" fill="none" stroke="'.$stroke.'" stroke-width="'.$sw.'"'.$extra.'/>';

        return match ($t) {
            'Modern' => [
                '<rect x=".5" y=".5" width="'.($w - 1).'" height="'.($h - 1).'" fill="none" stroke="#d6e0d9"/><rect width="34" height="'.$h.'" fill="'.$accent.'"/>',
                34 + $padX, $w - 1 - $padX, 1 + $padY, $h - 1 - $padY,
            ],
            'Minimal' => [$rect(.5, 1, '#aab7ae'), 1 + $padX, $w - 1 - $padX, 1 + $padY, $h - 1 - $padY],
            'Elegant' => [$rect(1.5, 3, '#B8912F').$rect(11, 2, '#B8912F'), 3 + $padX, $w - 3 - $padX, 3 + $padY, $h - 3 - $padY],
            'Corporate' => [
                '<rect x=".5" y=".5" width="'.($w - 1).'" height="'.($h - 1).'" fill="none" stroke="#d6e0d9"/><rect width="'.$w.'" height="30" fill="'.$accent.'"/>',
                1 + $padX, $w - 1 - $padX, 30 + $padY, $h - 1 - $padY,
            ],
            'Royal' => [$rect(3, 6, '#ffffff').$rect(10, 2, '#ffffff', ' opacity=".75"'), 6 + $padX, $w - 6 - $padX, 6 + $padY, $h - 6 - $padY],
            default => [$rect(1.67, 3.34, $accent).$rect(8.33, 3.34, $accent), 10 + $padX, $w - 10 - $padX, 10 + $padY, $h - 10 - $padY],
        };
    }

    // ---- images ---------------------------------------------------------------------------------------------------------

    /** @return list<array{src: string, pos: string, ar: float}> the system logo and every uploaded logo */
    private static function logos(Certificate $c, array $design): array
    {
        $pos = fn ($p) => in_array($p, ['left', 'right'], true) ? $p : 'center';
        $marks = [];
        if (($design['show_logo'] ?? true) !== false) {
            $src = null;
            if (! empty($design['logo_image']) && preg_match(self::DATA_IMAGE, $design['logo_image'])) {
                $src = $design['logo_image'];
            } else {
                $path = $design['logo_ref'] ?? ($c->issued_at ? null : BrandingSetting::current()->logo_path);
                $src = $path ? self::fileUri($path) : null;
            }
            if ($src) {
                $marks[] = ['src' => $src, 'pos' => $pos($design['logo_position'] ?? 'center')];
            }
        }
        foreach ($design['logos'] ?? [] as $l) {
            if (! empty($l['image']) && preg_match(self::DATA_IMAGE, $l['image'])) {
                $marks[] = ['src' => $l['image'], 'pos' => $pos($l['position'] ?? 'center')];
            }
        }

        return array_map(fn ($m) => $m + ['ar' => self::ratio($m['src'])], $marks);
    }

    private static function photo(Certificate $c, array $design): ?array
    {
        if (empty($design['show_profile'])) {
            return null;
        }
        // The student relation on a certificate loads only a few columns, so read the picture path itself.
        $path = \Illuminate\Support\Facades\DB::table('users')->where('id', $c->user_id)->value('avatar_url');
        $words = preg_split('/\s+/', trim($c->student->name), -1, PREG_SPLIT_NO_EMPTY);
        $initials = mb_strtoupper(implode('', array_map(fn ($w) => mb_substr($w, 0, 1), array_slice($words, 0, 2))));

        return ['src' => $path ? self::fileUri($path) : null, 'initials' => $initials];
    }

    private static function fileUri(string $path): ?string
    {
        try {
            $disk = Storage::disk('public');
            $bytes = $disk->exists($path) ? $disk->get($path) : null;
            $info = $bytes ? @getimagesizefromstring($bytes) : false;

            return $info ? 'data:'.$info['mime'].';base64,'.base64_encode($bytes) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function ratio(string $dataUri): float
    {
        $bytes = base64_decode(substr($dataUri, (int) strpos($dataUri, ',') + 1), true);
        $info = $bytes ? @getimagesizefromstring($bytes) : false;

        return $info && $info[1] > 0 ? $info[0] / $info[1] : 1.0;
    }

    private static function logoRow(array $marks, ?array $photo, string $photoSide, float $x0, float $w, float $y, bool $royal, string $accent, array $design): string
    {
        $cell = $w / 3;
        $h = 70.0;
        $svg = '';
        foreach (['left', 'center', 'right'] as $k => $side) {
            $items = [];
            if ($photo && $photoSide === $side) {
                $items[] = ['photo' => $photo, 'w' => 64.0, 'h' => 64.0];
            }
            foreach ($marks as $m) {
                if ($m['pos'] === $side) {
                    $items[] = ['src' => $m['src'], 'w' => $h * $m['ar'], 'h' => $h];
                }
            }
            if (! $items) {
                continue;
            }
            $total = array_sum(array_column($items, 'w')) + 10 * (count($items) - 1);
            $f = $total > $cell ? $cell / $total : 1.0;
            $total *= $f;
            $x = match ($side) { 'left' => $x0 + $k * $cell, 'center' => $x0 + $k * $cell + ($cell - $total) / 2, default => $x0 + ($k + 1) * $cell - $total };
            foreach ($items as $i => $it) {
                $iw = $it['w'] * $f;
                $ih = $it['h'] * $f;
                $iy = $y + (70 - $ih) / 2;
                if (isset($it['photo'])) {
                    $svg .= self::photoSvg($it['photo'], $x, $iy, $design, $accent, $royal, 'tp'.$k, $iw);
                } else {
                    if ($royal) {
                        $svg .= '<rect x="'.($x - 6).'" y="'.($iy - 3).'" width="'.($iw + 12).'" height="'.($ih + 6).'" rx="4" fill="#fff"/>';
                    }
                    $svg .= '<image x="'.round($x, 2).'" y="'.round($iy, 2).'" width="'.round($iw, 2).'" height="'.round($ih, 2).'" preserveAspectRatio="xMidYMid meet" xlink:href="'.$it['src'].'"/>';
                }
                $x += $iw + 10 * $f;
            }
        }

        return $svg;
    }

    private static function photoSvg(array $photo, float $x, float $y, array $design, string $accent, bool $royal, string $id, float $size = 64.0): string
    {
        $square = ($design['profile_shape'] ?? 'round') === 'square';
        $r = $square ? 10 * $size / 64 : $size / 2;
        $svg = '';
        if ($photo['src']) {
            $svg .= '<clipPath id="'.$id.'"><rect x="'.$x.'" y="'.$y.'" width="'.$size.'" height="'.$size.'" rx="'.$r.'"/></clipPath>'
                .'<image x="'.$x.'" y="'.$y.'" width="'.$size.'" height="'.$size.'" preserveAspectRatio="xMidYMid slice" clip-path="url(#'.$id.')" xlink:href="'.$photo['src'].'"/>';
        }

        if (! $photo['src']) {
            $svg .= '<rect x="'.$x.'" y="'.$y.'" width="'.$size.'" height="'.$size.'" rx="'.$r.'" fill="'.($royal ? '#ffffff' : $accent).'"/>'
                .'<text x="'.($x + $size / 2).'" y="'.($y + $size / 2 + 7).'" text-anchor="middle" font-family="Arial,sans-serif" font-size="20" font-weight="bold" fill="'.($royal ? $accent : '#ffffff').'">'.htmlspecialchars($photo['initials'] ?? '', ENT_XML1).'</text>';
        }

        return $svg;
    }

    // ---- footer ---------------------------------------------------------------------------------------------------------

    private static function footer(Certificate $c, array $design, string $no, string $date, float $x0, float $x1, float $y1, string $ink, string $muted, bool $royal, string $accent, string $font): string
    {
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $nx = $x0 + 65;
        $out = '<text x="'.$nx.'" y="'.($y1 - 29).'" text-anchor="middle" font-family="'.$font.'" font-size="11" fill="'.$ink.'">Certificate no.</text>'
            .'<text x="'.$nx.'" y="'.($y1 - 16).'" text-anchor="middle" font-family="'.$font.'" font-size="11" font-weight="bold" fill="'.$ink.'">'.$e($no).'</text>'
            .'<text x="'.$nx.'" y="'.($y1 - 3).'" text-anchor="middle" font-family="'.$font.'" font-size="9" fill="'.$muted.'">Issued '.$e($date).'</text>';

        if (! empty($design['show_qr'])) {
            $text = $c->number
                ? CertificateLinks::scan(app(CertificateQrService::class)->tokenFor($c->user_id, $c->course_id))
                : CertificateLinks::verify('pending');
            $m = QrCode::matrix($text);
            $n = count($m);
            $qx = ($x0 + $x1) / 2 - 31;
            $qy = $y1 - 62;
            if ($royal) {
                $out .= '<rect x="'.($qx - 4).'" y="'.($qy - 4).'" width="70" height="70" rx="4" fill="#fff"/>';
            }
            $out .= '<g transform="translate('.$qx.' '.$qy.') scale('.(62 / $n).')" shape-rendering="crispEdges"><path d="'.QrCode::svgPath($m).'" fill="#000"/></g>';
        }

        $sx = $x1 - 65;
        $out .= '<text x="'.$sx.'" y="'.($y1 - 15).'" text-anchor="middle" font-family="'.$font.'" font-size="11" fill="'.$ink.'">'.$e((string) ($design['signature_name'] ?? '')).'</text>'
            .'<text x="'.$sx.'" y="'.($y1 - 3).'" text-anchor="middle" font-family="'.$font.'" font-size="9" fill="'.$muted.'">'.$e((string) ($design['signature_role'] ?? '')).'</text>';
        if (! empty($design['signature_image']) && preg_match(self::DATA_IMAGE, $design['signature_image'])) {
            $ar = self::ratio($design['signature_image']);
            $sh = min(42.0, 130 / max($ar, .01));
            $out .= '<image x="'.($sx - $sh * $ar / 2).'" y="'.($y1 - 28 - $sh).'" width="'.($sh * $ar).'" height="'.$sh.'" preserveAspectRatio="xMidYMid meet" xlink:href="'.$design['signature_image'].'"/>';
        }

        return $out;
    }

    // ---- wording --------------------------------------------------------------------------------------------------------

    /** The wording with its placeholders filled; the student's name is wrapped in \x01 ... \x02 so it can be drawn bold. */
    private static function fill(string $body, string $name, string $course, string $score, string $date, string $no): string
    {
        return strtr($body, ['{student}' => "\x01".$name."\x02", '{course}' => $course, '{score}' => $score, '{date}' => $date, '{no}' => $no]);
    }

    /**
     * Breaks the wording into lines of at most `$max` characters.
     *
     * @return list<list<array{0: string, 1: bool}>> each line is a list of [text, bold] runs
     */
    private static function wrap(string $text, int $max): array
    {
        $words = [];
        $word = [];
        $bold = false;
        $push = function () use (&$words, &$word) {
            if ($word) {
                $words[] = $word;
                $word = [];
            }
        };
        foreach (mb_str_split($text) as $ch) {
            if ($ch === "\x01" || $ch === "\x02") {
                $bold = $ch === "\x01";
            } elseif (preg_match('/\s/u', $ch)) {
                $push();
            } else {
                $last = count($word) - 1;
                if ($last >= 0 && $word[$last][1] === $bold) {
                    $word[$last][0] .= $ch;
                } else {
                    $word[] = [$ch, $bold];
                }
            }
        }
        $push();

        $lines = [];
        $line = [];
        $len = 0;
        foreach ($words as $w) {
            $wl = array_sum(array_map(fn ($r) => mb_strlen($r[0]), $w));
            if ($line && $len + 1 + $wl > $max) {
                $lines[] = $line;
                $line = [];
                $len = 0;
            }
            if ($line) {
                $line[] = [' ', false];
                $len++;
            }
            array_push($line, ...$w);
            $len += $wl;
        }
        if ($line) {
            $lines[] = $line;
        }

        return $lines;
    }
}
