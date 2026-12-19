<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

/**
 * A QR code for the community's address on its web page, made here so the
 * page needs no library and no outside site (the server has no runtime
 * dependencies, and a script from elsewhere would tell that site about every
 * visitor).
 *
 * Byte mode, error correction level M, versions 1 to 10 (up to 213 bytes,
 * far more than an address needs), the mask chosen by the standard's four
 * penalty rules (ISO/IEC 18004).
 */
final class Qr
{
    /** Per version (index 1-10) at level M: [ec codewords per block, [[blocks, data codewords], ...]]. */
    private const BLOCKS = [
        1 => [10, [[1, 16]]],
        2 => [16, [[1, 28]]],
        3 => [26, [[1, 44]]],
        4 => [18, [[2, 32]]],
        5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]],
        7 => [18, [[4, 31]]],
        8 => [22, [[2, 38], [2, 39]]],
        9 => [22, [[3, 36], [2, 37]]],
        10 => [26, [[4, 43], [1, 44]]],
    ];

    private const ALIGN = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** @var list<int> */
    private static array $exp = [];
    /** @var list<int> */
    private static array $log = [];

    /**
     * The code as a square of booleans (true = dark), without the quiet zone.
     *
     * @return list<list<bool>>
     */
    public static function matrix(string $text): array
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $version = 0;
        foreach (self::BLOCKS as $v => [, $groups]) {
            $capacityBits = self::dataCodewords($groups) * 8;
            $needed = 4 + ($v < 10 ? 8 : 16) + 8 * count($bytes);
            if ($needed <= $capacityBits) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new \InvalidArgumentException('Too long for a QR code here');
        }
        $codewords = self::codewords($bytes, $version);
        $size = 17 + 4 * $version;
        [$base, $reserved] = self::functionPatterns($version, $size);
        $placed = self::placeData($base, $reserved, $codewords, $size);

        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $m = self::applyMask($placed, $reserved, $mask, $size);
            self::drawFormat($m, $mask, $size);
            if ($version >= 7) {
                self::drawVersion($m, $version, $size);
            }
            $score = self::penalty($m, $size);
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $m;
            }
        }
        return $best;
    }

    /** The code as an SVG image, with the standard four-module quiet zone. */
    public static function svg(string $text, string $dark = '#2b2a26', string $light = '#ffffff'): string
    {
        $m = self::matrix($text);
        $size = count($m);
        $full = $size + 8;
        $path = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $full . ' ' . $full
            . '" shape-rendering="crispEdges" role="img" aria-label="QR code for this address">'
            . '<rect width="' . $full . '" height="' . $full . '" fill="' . $light . '"/>'
            . '<path d="' . $path . '" fill="' . $dark . '"/></svg>';
    }

    /** @param list<array{int,int}> $groups */
    private static function dataCodewords(array $groups): int
    {
        $n = 0;
        foreach ($groups as [$blocks, $data]) {
            $n += $blocks * $data;
        }
        return $n;
    }

    /**
     * Data bits, padding, error correction and interleaving.
     *
     * @param list<int> $bytes
     * @return list<int>
     */
    private static function codewords(array $bytes, int $version): array
    {
        [$ecLen, $groups] = self::BLOCKS[$version];
        $capacity = self::dataCodewords($groups);
        $bits = [];
        $put = static function (int $value, int $length) use (&$bits): void {
            for ($i = $length - 1; $i >= 0; $i--) {
                $bits[] = ($value >> $i) & 1;
            }
        };
        $put(0b0100, 4);
        $put(count($bytes), $version < 10 ? 8 : 16);
        foreach ($bytes as $b) {
            $put($b, 8);
        }
        $put(0, min(4, $capacity * 8 - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        $data = [];
        foreach (array_chunk($bits, 8) as $byte) {
            $data[] = (int) bindec(implode('', $byte));
        }
        for ($pad = 0; count($data) < $capacity; $pad++) {
            $data[] = $pad % 2 === 0 ? 0xEC : 0x11;
        }

        $dataBlocks = [];
        $ecBlocks = [];
        $offset = 0;
        foreach ($groups as [$count, $len]) {
            for ($i = 0; $i < $count; $i++) {
                $block = array_slice($data, $offset, $len);
                $offset += $len;
                $dataBlocks[] = $block;
                $ecBlocks[] = self::reedSolomon($block, $ecLen);
            }
        }
        $out = [];
        $maxData = max(array_map('count', $dataBlocks));
        for ($i = 0; $i < $maxData; $i++) {
            foreach ($dataBlocks as $block) {
                if ($i < count($block)) {
                    $out[] = $block[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($ecBlocks as $block) {
                $out[] = $block[$i];
            }
        }
        return $out;
    }

    private static function tables(): void
    {
        if (self::$exp !== []) {
            return;
        }
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            self::$exp[$i] = self::$exp[$i - 255];
        }
    }

    private static function mul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        return self::$exp[self::$log[$a] + self::$log[$b]];
    }

    /**
     * @param list<int> $data
     * @return list<int>
     */
    private static function reedSolomon(array $data, int $ecLen): array
    {
        self::tables();
        $gen = [1];
        for ($i = 0; $i < $ecLen; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            foreach ($gen as $j => $c) {
                $next[$j] ^= $c;
                $next[$j + 1] ^= self::mul($c, self::$exp[$i]);
            }
            $gen = $next;
        }
        $rem = array_merge($data, array_fill(0, $ecLen, 0));
        for ($i = 0; $i < count($data); $i++) {
            $coef = $rem[$i];
            if ($coef !== 0) {
                foreach ($gen as $j => $g) {
                    $rem[$i + $j] ^= self::mul($g, $coef);
                }
            }
        }
        return array_slice($rem, count($data));
    }

    /**
     * Finder, separator, timing and alignment patterns, the dark module, and
     * the cells reserved for format and version information.
     *
     * @return array{list<list<bool>>, list<list<bool>>}
     */
    private static function functionPatterns(int $version, int $size): array
    {
        $m = array_fill(0, $size, array_fill(0, $size, false));
        $r = array_fill(0, $size, array_fill(0, $size, false));
        $set = static function (int $x, int $y, bool $on) use (&$m, &$r, $size): void {
            if ($x >= 0 && $y >= 0 && $x < $size && $y < $size) {
                $m[$y][$x] = $on;
                $r[$y][$x] = true;
            }
        };
        foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as [$fx, $fy]) {
            for ($dy = -1; $dy <= 7; $dy++) {
                for ($dx = -1; $dx <= 7; $dx++) {
                    $on = $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6
                        && ($dx === 0 || $dx === 6 || $dy === 0 || $dy === 6
                            || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4));
                    $set($fx + $dx, $fy + $dy, $on);
                }
            }
        }
        for ($i = 8; $i < $size - 8; $i++) {
            $set($i, 6, $i % 2 === 0);
            $set(6, $i, $i % 2 === 0);
        }
        $centers = self::ALIGN[$version];
        $last = count($centers) - 1;
        foreach ($centers as $i => $cy) {
            foreach ($centers as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue; // the three corners hold finder patterns
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $set(8, $size - 8, true); // the dark module
        for ($i = 0; $i < 9; $i++) {
            if (!$r[8][$i]) { $set($i, 8, false); }
            if (!$r[$i][8]) { $set(8, $i, false); }
        }
        for ($i = 0; $i < 8; $i++) {
            $set($size - 1 - $i, 8, false);
            if ($i < 7) { $set(8, $size - 1 - $i, false); }
        }
        if ($version >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $set($i, $size - 11 + $j, false);
                    $set($size - 11 + $j, $i, false);
                }
            }
        }
        return [$m, $r];
    }

    /**
     * @param list<list<bool>> $m
     * @param list<list<bool>> $r
     * @param list<int> $codewords
     * @return list<list<bool>>
     */
    private static function placeData(array $m, array $r, array $codewords, int $size): array
    {
        $bit = 0;
        $total = count($codewords) * 8;
        $upward = true;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5; // skip the vertical timing column
            }
            for ($i = 0; $i < $size; $i++) {
                $y = $upward ? $size - 1 - $i : $i;
                foreach ([$right, $right - 1] as $x) {
                    if ($r[$y][$x]) {
                        continue;
                    }
                    $on = false;
                    if ($bit < $total) {
                        $on = (($codewords[intdiv($bit, 8)] >> (7 - $bit % 8)) & 1) === 1;
                    }
                    $m[$y][$x] = $on;
                    $bit++;
                }
            }
            $upward = !$upward;
        }
        return $m;
    }

    /**
     * @param list<list<bool>> $m
     * @param list<list<bool>> $r
     * @return list<list<bool>>
     */
    private static function applyMask(array $m, array $r, int $mask, int $size): array
    {
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($r[$y][$x]) {
                    continue;
                }
                $flip = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                    5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                    6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                    7 => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
                };
                if ($flip) {
                    $m[$y][$x] = !$m[$y][$x];
                }
            }
        }
        return $m;
    }

    /** @param list<list<bool>> $m */
    private static function drawFormat(array &$m, int $mask, int $size): void
    {
        $data = (0b00 << 3) | $mask; // level M is 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $get = static fn(int $i): bool => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) { $m[$i][8] = $get($i); }
        $m[7][8] = $get(6);
        $m[8][8] = $get(7);
        $m[8][7] = $get(8);
        for ($i = 9; $i < 15; $i++) { $m[8][14 - $i] = $get($i); }
        for ($i = 0; $i < 8; $i++) { $m[8][$size - 1 - $i] = $get($i); }
        for ($i = 8; $i < 15; $i++) { $m[$size - 15 + $i][8] = $get($i); }
        $m[$size - 8][8] = true;
    }

    /** @param list<list<bool>> $m */
    private static function drawVersion(array &$m, int $version, int $size): void
    {
        $rem = $version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ ((($rem >> 11) & 1) * 0x1F25);
        }
        $bits = ($version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $on = (($bits >> $i) & 1) === 1;
            $a = $size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $m[$b][$a] = $on;
            $m[$a][$b] = $on;
        }
    }

    /** @param list<list<bool>> $m */
    private static function penalty(array $m, int $size): int
    {
        $score = 0;
        $lines = [];
        for ($i = 0; $i < $size; $i++) {
            $lines[] = $m[$i];
            $lines[] = array_column($m, $i);
        }
        foreach ($lines as $line) {
            // Rule 1: runs of five or more of one colour.
            $run = 1;
            for ($i = 1; $i <= $size; $i++) {
                if ($i < $size && $line[$i] === $line[$i - 1]) {
                    $run++;
                    continue;
                }
                if ($run >= 5) {
                    $score += 3 + ($run - 5);
                }
                $run = 1;
            }
            // Rule 3: 1:1:3:1:1 finder-like patterns with four light modules on one side.
            $s = '';
            foreach ($line as $on) {
                $s .= $on ? '1' : '0';
            }
            $padded = '0000' . $s . '0000';
            foreach (['10111010000', '00001011101'] as $pattern) {
                $offset = 0;
                while (($pos = strpos($padded, $pattern, $offset)) !== false) {
                    $score += 40;
                    $offset = $pos + 1;
                }
            }
        }
        // Rule 2: 2x2 blocks of one colour.
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $c = $m[$y][$x];
                if ($m[$y][$x + 1] === $c && $m[$y + 1][$x] === $c && $m[$y + 1][$x + 1] === $c) {
                    $score += 3;
                }
            }
        }
        // Rule 4: balance of dark and light.
        $dark = 0;
        foreach ($m as $row) {
            $dark += count(array_filter($row));
        }
        $percent = $dark * 100 / ($size * $size);
        $score += 10 * intdiv((int) abs($percent - 50), 5);
        return $score;
    }
}
