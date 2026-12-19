<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Purge
{
    public const RETENTION_HOURS = 24;
    public const EVERY_SECONDS = 3600;
    /** A session nobody has used for this long is dropped; that phone signs in again. */
    public const SESSION_IDLE_DAYS = 90;

    public static function cutoff(): string
    {
        return Clock::minus(self::RETENTION_HOURS * 3600);
    }

    /** Messages per batch: each batch is its own short transaction. */
    public const BATCH = 500;
    /**
     * How long the ids of purged messages are kept, so an outbox retry of
     * one whose first answer was lost is still answered as a duplicate
     * rather than stored again as new (second sweep L6). The outbox never
     * gives up, so no span covers every case; a week covers a phone that was
     * off for days.
     */
    public const TOMBSTONE_DAYS = 7;

    /**
     * Deletes everything older than the window, unconditionally (cron).
     * Returns how many messages went.
     */
    public static function run(Db $db, int $batch = self::BATCH): int
    {
        $db->run("UPDATE settings SET value = ? WHERE k = 'last_purge_at'", [Clock::now()]);
        return self::deleteOld($db, $batch);
    }

    /**
     * Called from /sync. One purge per hour, claimed atomically: only the
     * request whose UPDATE actually changes last_purge_at does the work, the
     * others see rowCount 0 and move on. A purge failure is logged and never
     * fails the poll it rode in on.
     */
    public static function maybeRun(Db $db): void
    {
        try {
            // A last run "in the future" means the clock was stepped back
            // since; without the second test the purge would pause until
            // real time caught up with it (audit L13). The claim commits on
            // its own; the work comes after, in short batches.
            $now = Clock::now();
            $claimed = $db->run("UPDATE settings SET value = ? WHERE k = 'last_purge_at' AND (value < ? OR value > ?)",
                [$now, Clock::minus(self::EVERY_SECONDS, $now), $now])->rowCount();
            if ($claimed === 1) {
                self::deleteOld($db, self::BATCH);
            }
        } catch (\Throwable $e) {
            error_log('sanechat: purge: ' . get_class($e) . ': ' . $e->getMessage());
        }
    }

    /**
     * One batch: up to [limit] messages received at or before [cutoff],
     * with their reactions and pictures, deleted by key in one short
     * transaction, their ids kept as tombstones. Returns how many messages
     * went. By key, a batch locks only its own rows: the single
     * LEFT JOIN delete before it could use no index, so at REPEATABLE READ
     * it locked every reaction row and gap until the purge committed, and
     * every reaction (holding the seq lock, so every post too) queued
     * behind it (second sweep L4: 1205 after 2 s). Never takes the seq lock.
     * [whileOpen] is for tests: it runs inside the open transaction.
     */
    public static function deleteBatch(Db $db, string $cutoff, int $limit = self::BATCH, ?callable $whileOpen = null,
        ?int &$selected = null): int
    {
        // A plain read: no locks.
        $rows = $db->all('SELECT id, channel_id FROM messages WHERE received_at <= ? ORDER BY received_at LIMIT ' . $limit, [$cutoff]);
        $selected = count($rows);
        if ($rows === []) {
            return 0;
        }
        $ids = array_column($rows, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        // READ COMMITTED for this one transaction: no gap locks, so a
        // reaction or a message whose key falls between two purged ones does
        // not wait either (at REPEATABLE READ, a reaction on a fresh message
        // still queued behind a batch). Nothing here needs a snapshot.
        $db->run('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        return $db->transaction(function (Db $db) use ($rows, $ids, $in, $cutoff, $whileOpen): int {
            $now = Clock::now();
            // The messages first, then their reactions: the order a reaction
            // writer takes them (a shared lock on the message, then its
            // reaction), so the two queue instead of deadlocking (review
            // minor 3).
            $db->all("SELECT id FROM messages WHERE id IN ($in) FOR UPDATE", $ids);
            $db->run('INSERT IGNORE INTO purged_messages (id, channel_id, purged_at) VALUES '
                . implode(',', array_fill(0, count($rows), '(?, ?, ?)')),
                array_merge(...array_map(static fn(array $r) => [$r['id'], $r['channel_id'], $now], $rows)));
            $db->run("DELETE FROM reactions WHERE msg_id IN ($in)", $ids);
            $db->run("DELETE FROM message_images WHERE msg_id IN ($in)", $ids);
            $n = $db->run("DELETE FROM messages WHERE id IN ($in) AND received_at <= ?", [...$ids, $cutoff])->rowCount();
            if ($whileOpen !== null) {
                $whileOpen(); // tests: what other sessions can do while a batch is open
            }
            return $n;
        });
    }

    private static function deleteOld(Db $db, int $batch): int
    {
        $cutoff = self::cutoff();
        $removed = 0;
        // On the number found, not deleted: with an overlapping purge
        // (cron and /sync) a batch can delete fewer than it found, and
        // stopping there left old rows for an hour (review minor 4).
        do {
            $removed += self::deleteBatch($db, $cutoff, $batch, null, $selected);
        } while ($selected === $batch);
        // A reaction that raced the purge can outlive its message (measured:
        // one orphan row surviving every later purge), and a picture the
        // same way (audit L8). Found with a plain read, deleted by key.
        foreach ([['reactions', 'r.msg_id, r.user_id', ['msg_id', 'user_id']], ['message_images', 'r.msg_id', ['msg_id']]] as [$t, $cols, $key]) {
            $orphans = $db->all("SELECT $cols FROM $t r LEFT JOIN messages m ON m.id = r.msg_id WHERE m.id IS NULL LIMIT 1000");
            foreach ($orphans as $o) {
                $db->run("DELETE FROM $t WHERE " . implode(' AND ', array_map(static fn($c) => "$c = ?", $key))
                    . ' AND NOT EXISTS (SELECT 1 FROM messages WHERE id = ?)', [...array_values($o), $o['msg_id']]);
            }
        }
        // Housekeeping that would otherwise grow for good (audit L7): sessions
        // idle for SESSION_IDLE_DAYS (last_seen_at moves at most hourly), and
        // throttle rows whose longest window and any lock have both passed.
        $db->run('DELETE FROM sessions WHERE last_seen_at < ?', [Clock::minus(self::SESSION_IDLE_DAYS * 86400)]);
        $db->run('DELETE FROM attempts WHERE window_start < ? AND (locked_until IS NULL OR locked_until <= ?)',
            [Clock::minus(Throttle::LONGEST_WINDOW), Clock::now()]);
        // A sign-in ladder a quiet day has already forgotten (Auth), and
        // wrong PINs nobody was told of within the idle-session span.
        // Kept while the address is known (a right PIN within
        // KNOWN_ADDRESS_DAYS).
        $db->run('DELETE FROM pin_ladders WHERE (failed_at IS NULL OR failed_at < ?) AND (locked_until IS NULL OR locked_until <= ?)
                  AND (ok_at IS NULL OR ok_at < ?)',
            [Clock::minus(Auth::LADDER_RESET_SECONDS), Clock::now(), Clock::minus(Auth::KNOWN_ADDRESS_DAYS * 86400)]);
        $db->run('DELETE FROM wrong_pins WHERE at < ?', [Clock::minus(self::SESSION_IDLE_DAYS * 86400)]);
        $db->run('DELETE FROM purged_messages WHERE purged_at < ?', [Clock::minus(self::TOMBSTONE_DAYS * 86400)]);
        // A removed person's old name is needed only while what they wrote
        // can still be served: everything of theirs is older than the
        // removal, so 24 hours after it nothing shows the name (second
        // sweep L7). The row stays, nameless, for removedUserIds.
        $db->run('UPDATE users SET removed_name = NULL WHERE removed_at <= ? AND removed_name IS NOT NULL', [$cutoff]);
        return $removed;
    }
}
