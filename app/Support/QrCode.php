<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * A small QR code encoder (byte mode, error correction level M, versions 1 to 10: up to 213 bytes), so a certificate image can carry
 * the same QR as the web portal without a package. matrix() returns rows of booleans (true = dark module).
 */
final class QrCode
{
    /** Per version (index 1..10): [ec codewords per block, [[blocks, data codewords per block], ...]] at level M. */
    private const BLOCKS = [
        1 => [10, [[1, 16]]], 2 => [16, [[1, 28]]], 3 => [26, [[1, 44]]], 4 => [18, [[2, 32]]], 5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]], 7 => [18, [[4, 31]]], 8 => [22, [[2, 38], [2, 39]]], 9 => [22, [[3, 36], [2, 37]]], 10 => [26, [[4, 43], [1, 44]]],
    ];

    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    /** @var array<int, array<int, bool>> */
    private array $m = [];

    /** @var array<int, array<int, bool>> */
    private array $fn = [];

    private int $size;

    private function __construct(private readonly int $version) {}

    /**
     * @param  int|null  $mask  force a mask pattern 0..7 (tests); otherwise the one with the lowest penalty is used
     * @return list<list<bool>>
     */
    public static function matrix(string $text, ?int $mask = null): array
    {
        $len = strlen($text);
        $version = null;
        foreach (self::BLOCKS as $v => [$ec, $groups]) {
            $data = array_sum(array_map(fn ($g) => $g[0] * $g[1], $groups));
            $bits = 4 + ($v >= 10 ? 16 : 8) + 8 * $len;
            if ($bits <= $data * 8) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            throw new InvalidArgumentException('Text is too long for the QR encoder.');
        }

        $qr = new self($version);

        return $qr->build($text, $mask);
    }

    /** One SVG <path d> for the dark modules, in module units (crisp squares). */
    public static function svgPath(array $matrix, int $x0 = 0, int $y0 = 0): string
    {
        $d = '';
        foreach ($matrix as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $d .= 'M'.($x0 + $x).' '.($y0 + $y).'h1v1h-1z';
                }
            }
        }

        return $d;
    }

    private function build(string $text, ?int $forceMask): array
    {
        $this->size = $this->version * 4 + 17;
        $codewords = $this->interleave($this->encodeData($text));

        $best = null;
        $bestScore = PHP_INT_MAX;
        foreach ($forceMask !== null ? [$forceMask] : range(0, 7) as $mask) {
            $this->reset();
            $this->drawFunctionPatterns();
            $this->drawCodewords($codewords);
            $this->applyMask($mask);
            $this->drawFormat($mask);
            $score = $forceMask !== null ? 0 : $this->penalty();
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $this->m;
            }
        }

        return array_map('array_values', $best);
    }

    // ---- data -------------------------------------------------------------------------------------------------------

    /** @return list<int> data codewords: mode, length, bytes, terminator and padding */
    private function encodeData(string $text): array
    {
        $bits = '0100'.str_pad(decbin(strlen($text)), $this->version >= 10 ? 16 : 8, '0', STR_PAD_LEFT);
        foreach (str_split($text) as $ch) {
            $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
        }
        $capacity = $this->dataCodewords() * 8;
        $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));
        $bits .= str_repeat('0', (8 - strlen($bits) % 8) % 8);
        $words = array_map('bindec', str_split($bits, 8));
        for ($pad = 0xEC; count($words) < $this->dataCodewords(); $pad ^= 0xEC ^ 0x11) {
            $words[] = $pad;
        }

        return $words;
    }

    private function dataCodewords(): int
    {
        return array_sum(array_map(fn ($g) => $g[0] * $g[1], self::BLOCKS[$this->version][1]));
    }

    /** @return list<int> */
    private function interleave(array $data): array
    {
        [$ecLen, $groups] = self::BLOCKS[$this->version];
        $blocks = [];
        $offset = 0;
        foreach ($groups as [$count, $len]) {
            for ($i = 0; $i < $count; $i++) {
                $chunk = array_slice($data, $offset, $len);
                $offset += $len;
                $blocks[] = ['data' => $chunk, 'ec' => $this->reedSolomon($chunk, $ecLen)];
            }
        }
        $out = [];
        $max = max(array_map(fn ($b) => count($b['data']), $blocks));
        for ($i = 0; $i < $max; $i++) {
            foreach ($blocks as $b) {
                if ($i < count($b['data'])) {
                    $out[] = $b['data'][$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($blocks as $b) {
                $out[] = $b['ec'][$i];
            }
        }

        return $out;
    }

    private static function gfMul(int $a, int $b): int
    {
        $r = 0;
        for ($i = 7; $i >= 0; $i--) {
            $r = ($r << 1) ^ (($r >> 7) * 0x11D);
            $r ^= (($b >> $i) & 1) * $a;
        }

        return $r;
    }

    /** @return list<int> */
    private function reedSolomon(array $data, int $degree): array
    {
        $div = array_fill(0, $degree, 0);
        $div[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $div[$j] = self::gfMul($div[$j], $root);
                if ($j + 1 < $degree) {
                    $div[$j] ^= $div[$j + 1];
                }
            }
            $root = self::gfMul($root, 2);
        }
        $rem = array_fill(0, $degree, 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($rem);
            $rem[] = 0;
            foreach ($div as $i => $coef) {
                $rem[$i] ^= self::gfMul($coef, $factor);
            }
        }

        return $rem;
    }

    // ---- matrix -----------------------------------------------------------------------------------------------------

    private function reset(): void
    {
        $row = array_fill(0, $this->size, false);
        $this->m = array_fill(0, $this->size, $row);
        $this->fn = array_fill(0, $this->size, $row);
    }

    private function set(int $x, int $y, bool $dark, bool $function = true): void
    {
        $this->m[$y][$x] = $dark;
        if ($function) {
            $this->fn[$y][$x] = true;
        }
    }

    private function drawFunctionPatterns(): void
    {
        $s = $this->size;
        for ($i = 0; $i < $s; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$s - 4, 3], [3, $s - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $s && $y >= 0 && $y < $s) {
                        $d = max(abs($dx), abs($dy));
                        $this->set($x, $y, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        $pos = self::ALIGN[$this->version];
        $last = count($pos) - 1;
        foreach ($pos as $i => $px) {
            foreach ($pos as $j => $py) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($px + $dx, $py + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormat(0);
        if ($this->version >= 7) {
            $rem = $this->version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($this->version << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $s - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $dark);
                $this->set($b, $a, $dark);
            }
        }
    }

    private function drawFormat(int $mask): void
    {
        $s = $this->size;
        $data = $mask; // error correction level M has format bits 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn (int $i) => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($s - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $s - 15 + $i, $bit($i));
        }
        $this->set(8, $s - 8, true);
    }

    private function drawCodewords(array $codewords): void
    {
        $s = $this->size;
        $total = count($codewords) * 8;
        $i = 0;
        for ($right = $s - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $s; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $s - 1 - $vert : $vert;
                    if (! $this->fn[$y][$x] && $i < $total) {
                        $this->m[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert && ! $this->fn[$y][$x]) {
                    $this->m[$y][$x] = ! $this->m[$y][$x];
                }
            }
        }
    }

    private function penalty(): int
    {
        $s = $this->size;
        $score = 0;
        $lines = [];
        for ($i = 0; $i < $s; $i++) {
            $lines[] = $this->m[$i];
            $lines[] = array_column($this->m, $i);
        }
        foreach ($lines as $line) {
            $run = 1;
            for ($i = 1; $i <= $s; $i++) {
                if ($i < $s && $line[$i] === $line[$i - 1]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $score += 3 + $run - 5;
                    }
                    $run = 1;
                }
            }
            $str = implode('', array_map(fn ($b) => $b ? '1' : '0', $line));
            $score += 40 * (substr_count($str, '10111010000') + substr_count($str, '00001011101'));
        }
        for ($y = 0; $y < $s - 1; $y++) {
            for ($x = 0; $x < $s - 1; $x++) {
                $c = $this->m[$y][$x];
                if ($c === $this->m[$y][$x + 1] && $c === $this->m[$y + 1][$x] && $c === $this->m[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        $dark = array_sum(array_map(fn ($r) => count(array_filter($r)), $this->m));
        $score += 10 * intdiv(abs($dark * 20 - $s * $s * 10) + $s * $s - 1, $s * $s) ;

        return $score;
    }
}
