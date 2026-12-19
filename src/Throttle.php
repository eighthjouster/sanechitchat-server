<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Throttle
{
    /** Registrations per address per hour. A whole class behind one router fits. */
    public const REGISTER_PER_HOUR = 30;
    /**
     * Name checks per address per hour (POST /names/check, before the PIN
     * step of registering). Twice registration's budget, so a class trying
     * a name or two each fits; it says no more than a refused registration
     * already said, so it only has to stop a machine listing names quickly.
     */
    public const NAME_CHECKS_PER_HOUR = 60;
    /**
     * Wrong passcodes per address, across every account, within JOIN_WINDOW,
     * before that address may not join for JOIN_WINDOW. The same budget as
     * sign-in: each account already stops at five of its own (Auth), so this
     * only has to stop one machine spreading guesses over throwaway accounts,
     * which registration's 30 an hour bounds anyway. Every join holds a slot
     * until its passcode is checked, so at 5 a class joining at once from one
     * router was told "too many tries" with no wrong passcode at all (pass-2
     * review P2).
     */
    public const JOIN_FAILURES = 30;
    public const JOIN_WINDOW = 900;
    /** The default lock length for take(). */
    public const LOCK_SECONDS = 300;
    /**
     * Wrong PINs per address, across every account, before that address may
     * not sign in for LOGIN_WINDOW. Guessing at an account is limited by its
     * own ladders (Auth: five per address, escalating, and an account-wide
     * lock); this only stops one machine spreading guesses over many
     * accounts. At 30 a class behind one router, each pupil mistyping once,
     * locked every correct sign-in out for 15 minutes (second sweep review),
     * so it sits far above a class. Taken with take() before the PIN is
     * checked, so a parallel burst is held to exactly this many
     * (bin/concurrency-check.sh measures it), and handed back unless the PIN
     * was wrong or the request failed.
     */
    public const LOGIN_FAILURES = 100;
    public const LOGIN_WINDOW = 900;
    /**
     * Posts and reactions per person, per minute (second sweep M1): one
     * member must not be able to fill every phone's /sync, and a classroom
     * never talks this fast. Counted before any work, like registrations.
     */
    public const WRITE_WINDOW = 60;

    /** A refusal of a write over its pace: 429, which the app waits out. */
    public static function slowDown(): ApiError
    {
        return new ApiError('slow_down', 'too many in a minute; wait a moment', 429);
    }

    /** The longest window above (registrations); Purge drops rows older than it. */
    public const LONGEST_WINDOW = 3600;

    public function __construct(private readonly Db $db) {}

    /**
     * The address a limit is counted against. IPv4 as is. IPv6 by its /64,
     * which is one network: keyed on the full address, one network has about
     * 2^64 of them and the per-address limits would not apply at all
     * (measured: 100 registrations from one /64, 100 accepted). A home
     * connection is usually delegated more than one /64 (a /56 or a /48),
     * so someone using a /56 gets up to 256 times each cap; see A10.11.
     * An IPv4-mapped IPv6 address counts as the IPv4 address.
     */
    public static function addressKey(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin === false || strlen($bin) !== 16) {
            return $ip;
        }
        if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return (string) inet_ntop(substr($bin, 12));
        }
        return bin2hex(substr($bin, 0, 8)) . '/64';
    }

    /**
     * Checks and counts in one step, under the row lock: refuses with 423
     * when [key] is locked, otherwise counts this request at once. With a
     * check and a count apart, every request of a parallel burst passed the
     * check before any count landed (pass-1 review m2). A request that turns
     * out not to count (a right PIN) is handed back with giveBack(). The
     * lock length is separate from the window on purpose: "30 an hour" needs
     * an hour-long lock, or it is really 30 per five minutes.
     */
    public function take(string $key, int $limit, int $windowSeconds, ?int $lockSeconds = null,
        ?ApiError $refusal = null): void
    {
        $now = Clock::now();
        $refused = $this->db->transaction(function (Db $db) use ($key, $limit, $windowSeconds, $lockSeconds, $now): bool {
            // Make sure the row exists first, then lock it. A FOR UPDATE on a
            // missing key takes a gap lock, and two first requests deadlock on
            // it (measured: 7 deadlocks in 300 parallel registrations).
            $db->run('INSERT INTO attempts (k, count, window_start) VALUES (?, 0, ?) ON DUPLICATE KEY UPDATE k = k', [$key, $now]);
            $row = $db->one('SELECT count, window_start, locked_until FROM attempts WHERE k = ? FOR UPDATE', [$key]);
            if ($row['locked_until'] !== null && $row['locked_until'] > $now) {
                return true;
            }
            // A window that has passed, or a lock that has run out, starts afresh.
            $fresh = $row['locked_until'] !== null || $row['window_start'] < Clock::minus($windowSeconds, $now);
            $count = $fresh ? 1 : (int) $row['count'] + 1;
            $start = $count === 1 ? $now : $row['window_start'];
            $lock = $count >= $limit ? Clock::minus(-($lockSeconds ?? self::LOCK_SECONDS), $now) : null;
            // The count is kept when the lock is set, so a giveBack() can
            // tell that the lock is no longer earned.
            $db->run('UPDATE attempts SET count = ?, window_start = ?, locked_until = ? WHERE k = ?',
                [$count, $start, $lock, $key]);
            return false;
        });
        if ($refused) {
            throw $refusal ?? new ApiError('locked', 'too many attempts; try again later', 423);
        }
    }

    /** Hands back one take(); a lock that count no longer reaches [limit] for is lifted. */
    public function giveBack(string $key, int $limit): void
    {
        $this->db->run('UPDATE attempts SET count = GREATEST(count - 1, 0),
                          locked_until = IF(count < ?, NULL, locked_until) WHERE k = ?', [$limit, $key]);
    }
}
