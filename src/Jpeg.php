<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

/**
 * A picture as it is stored (second sweep L9): only what draws it. Checked
 * by its frame header alone, a JPEG kept whatever else it carried, byte for
 * byte: an EXIF block with where it was taken, a comment, or a whole file
 * after its end marker, served to every member. The app sends clean JPEGs
 * (lib/media/image_prep.dart); this holds for any client.
 */
final class Jpeg
{
    /**
     * [bytes] without metadata segments (APP1 to APP13 and APP15: EXIF, XMP,
     * IPTC, ICC and the rest; APP0 unless it is JFIF or JFXX; comments) and
     * without anything after the end marker. Null when it is not a whole
     * JPEG: no SOI, a segment running past the end, or no EOI. A walk over
     * the markers, so it needs no GD.
     */
    public static function strip(string $bytes): ?string
    {
        $n = strlen($bytes);
        if ($n < 4 || $bytes[0] !== "\xFF" || $bytes[1] !== "\xD8") {
            return null;
        }
        $out = "\xFF\xD8";
        $i = 2;
        while ($i < $n) {
            if ($bytes[$i] !== "\xFF") {
                return null;
            }
            while ($i + 1 < $n && $bytes[$i + 1] === "\xFF") {
                $i++; // fill bytes
            }
            if ($i + 1 >= $n) {
                return null;
            }
            $m = ord($bytes[$i + 1]);
            if ($m === 0xD9) {
                return $out . "\xFF\xD9"; // the end; whatever follows goes
            }
            if ($m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) {
                $out .= "\xFF" . chr($m); // no length
                $i += 2;
                continue;
            }
            if ($i + 3 >= $n) {
                return null;
            }
            $len = (ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]);
            if ($len < 2 || $i + 2 + $len > $n) {
                return null;
            }
            $segment = substr($bytes, $i, 2 + $len);
            $i += 2 + $len;
            if ($m === 0xDA) {
                // Start of scan: the entropy-coded data runs to the next
                // marker that is not a stuffed 0xFF00 or a restart marker.
                $j = $i;
                while ($j + 1 < $n) {
                    if ($bytes[$j] === "\xFF") {
                        $next = ord($bytes[$j + 1]);
                        if ($next !== 0x00 && !($next >= 0xD0 && $next <= 0xD7) && $next !== 0xFF) {
                            break;
                        }
                    }
                    $j++;
                }
                $out .= $segment . substr($bytes, $i, $j - $i);
                $i = $j;
                continue;
            }
            $keep = match (true) {
                $m === 0xE0 => str_starts_with(substr($segment, 4), "JFIF\0") || str_starts_with(substr($segment, 4), "JFXX\0"),
                $m === 0xEE => true,                    // APP14 Adobe: colour transform, needed to draw
                $m >= 0xE1 && $m <= 0xEF => false,      // EXIF, XMP, ICC, IPTC, ...
                $m === 0xFE => false,                   // comment
                default => true,                        // tables, frame headers
            };
            if ($keep) {
                $out .= $segment;
            }
        }
        return null;
    }

    /**
     * strip(), then, where PHP has GD and the picture decodes, drawn again
     * as a fresh JPEG (and stripped of the comment GD writes), so nothing
     * of the sender's file is kept but its pixels. The stripped bytes when
     * there is no GD, the picture does not decode, or the new one would be
     * over [maxBytes]. Null when it is not a whole JPEG.
     */
    public static function clean(string $bytes, int $maxBytes): ?string
    {
        $stripped = self::strip($bytes);
        if ($stripped === null || !function_exists('imagecreatefromstring')) {
            return $stripped;
        }
        $im = @imagecreatefromstring($stripped);
        if ($im === false) {
            return $stripped;
        }
        ob_start();
        $ok = @imagejpeg($im, null, 85);
        $again = (string) ob_get_clean();
        $redrawn = $ok ? self::strip($again) : null;
        return $redrawn !== null && strlen($redrawn) <= $maxBytes ? $redrawn : $stripped;
    }
}
