<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\ApiError;
use Sane\Clock;
use Sane\Db;
use Sane\Request;
use Sane\Response;
use Sane\Throttle;

final class Reactions
{
    /** Mirrors lib/core/reactions.dart. 'none' is the tombstone. */
    /** Reactions per person per minute (second sweep M1). */
    public const REACTIONS_PER_MINUTE = 60;

    public const SLUGS = ['up', 'heart', 'joy', 'wow', 'sad', 'pray', 'none'];

    public static function put(Db $db, Request $req, array $options): Response
    {
        (new Throttle($db))->take('react:' . $req->user['id'], self::REACTIONS_PER_MINUTE, Throttle::WRITE_WINDOW,
            Throttle::WRITE_WINDOW, Throttle::slowDown());
        $msgId = $req->params['msgId'];
        $slug = $req->str('slug', 16);
        if (!in_array($slug, self::SLUGS, true)) {
            throw new ApiError('bad_slug', 'unknown reaction', 400);
        }
        // The same visibility rule as /sync: a message you were never sent is
        // not one you can decorate.
        $message = $db->one('SELECT m.id FROM messages m
            JOIN memberships mb ON mb.channel_id = m.channel_id AND mb.user_id = ? AND mb.state = \'approved\'
            WHERE m.id = ? AND m.received_at >= mb.approved_at AND m.received_at > ?',
            [$req->user['id'], $msgId, \Sane\Purge::cutoff()]);
        if ($message === null) {
            throw new ApiError('not_a_member', 'not an approved member of that channel', 403);
        }
        $at = Clock::fromIso($req->str('updatedAt', 40)) ?? Clock::now();
        // Never in the future: a far-future updatedAt would win against every
        // later write by the same person, their own tombstone included. No
        // floor and no slack: an old timestamp simply loses, which is the rule,
        // and a floor that moves with the clock would let an older replay win.
        // The stored value has microseconds, so a later write must carry at
        // least that precision to beat a clamped one; the app sends DateTime.now().
        $at = min($at, Clock::now());
        $db->transaction(function (Db $db) use ($msgId, $slug, $at, $req) {
            // Seq lock first (A2's rule). It also serialises two parallel
            // reactions by the same person, so the newer-wins check below
            // cannot lose an update.
            $seq = $db->nextSeq();
            // Visibility again, now under the lock, for the same reason as
            // Messages::post: the check above is only the fast refusal.
            $still = $db->one('SELECT 1 FROM messages m
                JOIN memberships mb ON mb.channel_id = m.channel_id AND mb.user_id = ? AND mb.state = \'approved\'
                WHERE m.id = ? AND m.received_at >= mb.approved_at AND m.received_at > ? LOCK IN SHARE MODE',
                [$req->user['id'], $msgId, \Sane\Purge::cutoff()]);
            if ($still === null) {
                throw new ApiError('not_a_member', 'not an approved member of that channel', 403);
            }
            $existing = $db->one('SELECT updated_at FROM reactions WHERE msg_id = ? AND user_id = ?', [$msgId, $req->user['id']]);
            // A replayed older write must not undo a newer decision.
            if ($existing !== null && $existing['updated_at'] > $at) {
                return;
            }
            $db->run('INSERT INTO reactions (msg_id, user_id, seq, slug, updated_at) VALUES (?, ?, ?, ?, ?)
                      ON DUPLICATE KEY UPDATE seq = VALUES(seq), slug = VALUES(slug), updated_at = VALUES(updated_at)',
                [$msgId, $req->user['id'], $seq, $slug, $at]);
        });
        return Response::json(['ok' => true]);
    }

    /**
     * Visible reactions with `since < seq <= upTo`, the range a /sync page
     * covers, oldest first, at most [limit]. Each carries its seq under
     * 'seq', for the caller to cut the page at; Sync removes it.
     */
    public static function since(Db $db, string $me, int $since, int $upTo, string $cutoff, int $limit): array
    {
        $rows = $db->all('SELECT r.msg_id, r.user_id, r.seq, r.slug, r.updated_at, COALESCE(u.username, u.removed_name) AS username
            FROM reactions r
            JOIN messages m ON m.id = r.msg_id
            JOIN memberships mb ON mb.channel_id = m.channel_id AND mb.user_id = ? AND mb.state = \'approved\'
            JOIN users u ON u.id = r.user_id
            WHERE r.seq > ? AND r.seq <= ? AND m.received_at >= mb.approved_at AND m.received_at > ?
            ORDER BY r.seq LIMIT ' . $limit, [$me, $since, $upTo, $cutoff]);
        return array_map(static fn(array $r) => [
            'msgId' => $r['msg_id'],
            'userId' => $r['user_id'],
            'reactorName' => $r['username'],
            'slug' => $r['slug'],
            'updatedAt' => Clock::iso($r['updated_at']),
            'seq' => (int) $r['seq'],
        ], $rows);
    }
}
