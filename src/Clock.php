<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Clock
{
    public const FORMAT = 'Y-m-d H:i:s.u';

    /** Test seam: a fixed "now", as a DATETIME(6) string. */
    public static ?string $frozen = null;

    public static function now(): string
    {
        return self::$frozen ?? (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(self::FORMAT);
    }

    /** Now minus [seconds]. A negative value moves forward, which tests use. */
    public static function minus(int $seconds, ?string $from = null): string
    {
        $t = new \DateTimeImmutable($from ?? self::now(), new \DateTimeZone('UTC'));
        return $t->modify(sprintf('%+d seconds', -$seconds))->format(self::FORMAT);
    }

    /** DATETIME(6) text -> ISO 8601 with a Z, which is what Dart parses as UTC. */
    public static function iso(string $dbTime): string
    {
        return str_replace(' ', 'T', $dbTime) . 'Z';
    }

    /**
     * ISO 8601 from a client -> DATETIME(6) text, or null for anything else.
     * Strict: date, `T`, time, optional fraction, and `Z` or an explicit
     * offset. A time without an offset was read in the host's time zone, and
     * "now" or "+1 week" were accepted as times (audit L12).
     */
    public static function fromIso(?string $iso): ?string
    {
        if ($iso === null || !preg_match(
                '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,9})?(Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)\z/',
                $iso, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        try {
            $t = new \DateTimeImmutable($iso);
        } catch (\Exception) {
            return null;
        }
        // DATETIME(6) cannot hold a negative or four-digit-padded early year;
        // treat anything before year 1000 as unparseable rather than a 500.
        $year = (int) $t->format('Y');
        if ($year < 1000 || $year > 9999) {
            return null;
        }
        return $t->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMAT);
    }
}
