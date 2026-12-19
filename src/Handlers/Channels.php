<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\ApiError;
use Sane\Auth;
use Sane\Clock;
use Sane\Db;
use Sane\Request;
use Sane\Response;
use Sane\Throttle;
use function Sane\uuid;

final class Channels
{
    /** @var array<int, string> dummy hashes by cost, made once per process */
    private static array $dummy = [];

    /**
     * A bcrypt hash of nothing anyone will type, for constant-time refusals,
     * at the same cost as real passcodes (pin_cost, default 10). A fixed
     * cost-10 hash answered measurably faster than a real channel once an
     * owner raised pin_cost (audit L2). A real hash of a random secret:
     * password_verify against a malformed string returns false without
     * doing the work, which would defeat the point.
     */
    public static function dummyHash(?int $cost): string
    {
        $cost ??= 10;
        return self::$dummy[$cost] ??= Auth::hashPin(bin2hex(random_bytes(16)), $cost);
    }

    /**
     * The channel icon's colour: one of 28 presets the app draws, 7 colours
     * by 4 strengths, numbered row by row. 1 is the app's green.
     */
    public const COLORS = 28;
    public const DEFAULT_COLOR = 1;

    /** The colour in the request: [fallback] when none is given, 400 when it is not a preset. */
    private static function color(Request $req, ?int $fallback): int
    {
        $v = $req->json['color'] ?? $fallback;
        if (!is_int($v) || $v < 0 || $v >= self::COLORS) {
            throw new ApiError('bad_color', 'color must be a whole number from 0 to ' . (self::COLORS - 1), 400);
        }
        return $v;
    }

    public static function create(Db $db, Request $req, array $options): Response
    {
        // Read one over the limit and refuse it: cut silently, a long name
        // became a different, shorter channel with a success answer (audit L3).
        $name = $req->str('name', 81);
        $passcode = $req->str('passcode', 16);
        if (!\Sane\Text::isPrintableName($name, 80)) {
            throw new ApiError('bad_name', 'channel name must be 1 to 80 printable characters', 400);
        }
        Auth::validatePin($passcode);
        $color = self::color($req, self::DEFAULT_COLOR);
        $id = uuid();
        $now = Clock::now();
        $cost = isset($options['pin_cost']) ? (int) $options['pin_cost'] : null;
        try {
            $db->transaction(function (Db $db) use ($id, $name, $passcode, $color, $now, $req, $cost) {
                $db->run('INSERT INTO channels (id, name, passcode_hash, color, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$id, $name, Auth::hashPin($passcode, $cost), $color, $now]);
                // The person who made it is in it, approved, or nobody could ever let them in.
                $db->run("INSERT INTO memberships (channel_id, user_id, state, approved_at, updated_at) VALUES (?, ?, 'approved', ?, ?)",
                    [$id, $req->user['id'], $now, $now]);
            });
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new ApiError('name_taken', 'a channel with that name exists', 409);
            }
            throw $e;
        }
        return Response::json(['channelId' => $id, 'name' => $name, 'myState' => 'approved', 'color' => $color]);
    }

    /**
     * A moderator gives a channel another passcode. It is only asked for at
     * the door: people already in stay in, requests already waiting stay
     * waiting, and messages are untouched. The old passcode stops working.
     */
    public static function setPasscode(Db $db, Request $req, array $options): Response
    {
        $passcode = $req->str('passcode', 16);
        Auth::validatePin($passcode);
        $id = $req->params['channelId'];
        if ($db->one('SELECT 1 FROM channels WHERE id = ?', [$id]) === null) {
            throw new ApiError('not_found', 'no such channel', 404);
        }
        $cost = isset($options['pin_cost']) ? (int) $options['pin_cost'] : null;
        $db->run('UPDATE channels SET passcode_hash = ? WHERE id = ?', [Auth::hashPin($passcode, $cost), $id]);
        return Response::json(['ok' => true]);
    }

    /**
     * A moderator deletes a channel for everyone: its messages, pictures,
     * reactions, memberships and the row itself, so its name is free again.
     * A phone learns of it as it does a refused request: the channel is gone
     * from its /sync, and it drops it from the list. Reports of its messages
     * stay, each with its own copy, until the moderator clears them.
     */
    public static function delete(Db $db, Request $req, array $options): Response
    {
        $id = $req->params['channelId'];
        $db->transaction(static function (Db $db) use ($id): void {
            // Locked, so two deletions at once do not both answer ok.
            if ($db->one('SELECT 1 FROM channels WHERE id = ? FOR UPDATE', [$id]) === null) {
                throw new ApiError('not_found', 'no such channel', 404);
            }
            $theirs = 'SELECT id FROM messages WHERE channel_id = ?';
            $db->run("DELETE FROM reactions WHERE msg_id IN ($theirs)", [$id]);
            $db->run("DELETE FROM message_images WHERE msg_id IN ($theirs)", [$id]);
            $db->run('DELETE FROM messages WHERE channel_id = ?', [$id]);
            $db->run('DELETE FROM purged_messages WHERE channel_id = ?', [$id]);
            $db->run('DELETE FROM removed_messages WHERE channel_id = ?', [$id]);
            $db->run('DELETE FROM memberships WHERE channel_id = ?', [$id]);
            $db->run('DELETE FROM channels WHERE id = ?', [$id]);
        });
        return Response::json(['ok' => true]);
    }

    /** A moderator gives a channel's icon another colour; everyone sees it at their next sync. */
    public static function setColor(Db $db, Request $req, array $options): Response
    {
        $color = self::color($req, null);
        $id = $req->params['channelId'];
        if ($db->one('SELECT 1 FROM channels WHERE id = ?', [$id]) === null) {
            throw new ApiError('not_found', 'no such channel', 404);
        }
        $db->run('UPDATE channels SET color = ? WHERE id = ?', [$color, $id]);
        return Response::json(['ok' => true, 'color' => $color]);
    }

    /** How many names a search answers with, and how few letters it takes. */
    public const SEARCH_LIMIT = 5;
    public const SEARCH_MIN = 2;

    /**
     * Channel names containing what the person has typed, for the join
     * screen's suggestions: at most five, those that start with it first.
     * Names only, and not of channels the person is in or waiting for. Any
     * signed-in member may ask, so a channel's name is no secret inside the
     * community (decided 2026-11-29); the passcode and the
     * moderator's approval still guard the door.
     */
    public static function search(Db $db, Request $req, array $options): Response
    {
        $q = $req->query['q'] ?? '';
        $q = is_string($q) ? trim($q) : '';
        if (mb_strlen($q) < self::SEARCH_MIN || mb_strlen($q) > 80) {
            return Response::json(['names' => []]);
        }
        $like = addcslashes($q, '\\%_');
        $rows = $db->all("SELECT name FROM channels
                           WHERE name LIKE ? ESCAPE '\\\\'
                             AND id NOT IN (SELECT channel_id FROM memberships
                                             WHERE user_id = ? AND state IN ('approved', 'pending'))
                           ORDER BY (name LIKE ? ESCAPE '\\\\') DESC, name
                           LIMIT " . self::SEARCH_LIMIT,
            ["%$like%", $req->user['id'], "$like%"]);
        return Response::json(['names' => array_column($rows, 'name')]);
    }

    public static function join(Db $db, Request $req, array $options): Response
    {
        $u = $req->user;
        if ($u['role'] === 'moderator') {
            // The moderator sets the passcodes and lets people in, so is asked
            // for neither: the name is enough, and they are in at once. No
            // guessing to limit either; every name is on their Moderate screen.
            $name = $req->str('channelName', 81);
            $channel = mb_strlen($name) > 80 ? null : $db->one('SELECT * FROM channels WHERE name = ?', [$name]);
            if ($channel === null) {
                throw new ApiError('no_match', 'no channel has that name', 403);
            }
            return Response::json(['channelId' => $channel['id'], 'name' => $channel['name'],
                'myState' => self::ask($db, $channel, $u['id'], true), 'color' => (int) $channel['color']]);
        }
        // Two limits: per account (a throwaway account cannot be recycled past
        // five guesses) and per address (30 in 15 minutes, whatever the
        // account; see Throttle::JOIN_FAILURES).
        // The address slot is taken before the passcode is checked, as for
        // sign-in, so a parallel burst over many accounts is held to the
        // limit too (measured with check() and hit() apart: 15 of 32 wrong
        // guesses from one address answered, at 10 workers), and handed back
        // unless the passcode was wrong.
        $throttle = new Throttle($db);
        $addrKey = 'join:' . Throttle::addressKey($req->remoteAddr);
        $throttle->take($addrKey, Throttle::JOIN_FAILURES, Throttle::JOIN_WINDOW, Throttle::JOIN_WINDOW);
        $wrong = false;
        try {
            [$channel, $state] = self::checkPasscodeAndAsk($db, $req, $options, $u['id']);
            $wrong = $channel === null;
        } finally {
            if (!$wrong) {
                $throttle->giveBack($addrKey, Throttle::JOIN_FAILURES);
            }
        }
        if ($channel === null) {
            throw new ApiError('no_match', 'channel name and passcode do not match', 403);
        }
        // Deliberately NO reset of either counter on success: a member who
        // holds one valid passcode must not be able to alternate it with
        // guesses at another channel and never be locked (measured: 25 wrong
        // guesses that way, no lock). The per-address window expires on its
        // own, and failed_joins already resets to 0 when the lock is set.
        return Response::json(['channelId' => $channel['id'], 'name' => $channel['name'], 'myState' => $state,
            'color' => (int) $channel['color']]);
    }

    /**
     * The request itself, made under the person's row lock in the same
     * transaction that checked the passcode: a removal (which takes that
     * lock) either comes first, and the person is gone, or waits and then
     * turns the request into kicked. Made after the lock, a join racing the
     * removal left a removed person with a request the moderator could
     * approve (second sweep L1).
     */
    private static function ask(Db $db, array $channel, string $userId, bool $moderator = false): string
    {
        // Already in: asking again must not demote an approved member to
        // pending (the Sheets-era client did exactly that).
        $existing = $db->one('SELECT state FROM memberships WHERE channel_id = ? AND user_id = ?', [$channel['id'], $userId]);
        if ($existing !== null && $existing['state'] === 'approved') {
            return 'approved';
        }
        $now = Clock::now();
        if ($moderator) {
            // The moderator is the one who lets people in, so their own
            // request needs no one's yes: in at once, also after leaving.
            $db->run("INSERT INTO memberships (channel_id, user_id, state, approved_at, updated_at) VALUES (?, ?, 'approved', ?, ?)
                      ON DUPLICATE KEY UPDATE approved_at = VALUES(approved_at), updated_at = VALUES(updated_at), state = 'approved'",
                [$channel['id'], $userId, $now, $now]);
            return 'approved';
        }
        // Otherwise pending — including after leaving or being removed. The
        // upsert is itself conditional, because the check above is a plain
        // read: an approval committing in between must not be overwritten.
        // Column order matters (MariaDB assigns left to right, and state must
        // be compared before it changes).
        $db->run("INSERT INTO memberships (channel_id, user_id, state, approved_at, updated_at) VALUES (?, ?, 'pending', NULL, ?)
                  ON DUPLICATE KEY UPDATE
                    approved_at = IF(state = 'approved', approved_at, NULL),
                    updated_at = IF(state = 'approved', updated_at, VALUES(updated_at)),
                    state = IF(state = 'approved', 'approved', 'pending')",
            [$channel['id'], $userId, $now]);
        // Read back rather than assume: if an approval won the race above,
        // the row is still approved and the answer must say so (A3).
        $row = $db->one('SELECT state FROM memberships WHERE channel_id = ? AND user_id = ?', [$channel['id'], $userId]);
        return $row['state'] ?? 'pending';
    }

    /**
     * [channel, state]: the channel named in the request and the state the
     * request left this person in when its passcode is right, [null, null]
     * when either is wrong; 423 when this account is locked out of joining,
     * 401 when the person was removed meanwhile.
     */
    private static function checkPasscodeAndAsk(Db $db, Request $req, array $options, string $userId): array
    {
        // Read one over the limit, as create does: an 81-character name is
        // no channel's, never the first 80 characters of one (second sweep L10).
        $name = $req->str('channelName', 81);
        $channel = mb_strlen($name) > 80 ? null : $db->one('SELECT * FROM channels WHERE name = ?', [$name]);
        // One answer for both failures, and the same cost: a missing channel
        // still runs bcrypt against a fixed hash, or the timing would say
        // which names exist. (Usernames are enumerable anyway, see A9; channel
        // names are the one thing the join screen is careful not to leak.)
        $hash = $channel['passcode_hash']
            ?? self::dummyHash(isset($options['pin_cost']) ? (int) $options['pin_cost'] : null);
        $passcode = $req->str('passcode', 16);
        $state = null;
        // Under the user's row lock, for the same reason as login (Auth::attempt).
        $result = (new Auth($db, $options))->attempt($userId, 'join',
            static fn() => password_verify($passcode, $hash) && $channel !== null,
            static function (Db $db) use ($channel, $userId, &$state): void {
                $state = self::ask($db, $channel, $userId);
            });
        if ($result === 'locked') {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        if ($result === 'gone') {
            throw new ApiError('unauthorized', 'sign in again', 401);
        }
        return $result === 'ok' ? [$channel, $state] : [null, null];
    }

    public static function leave(Db $db, Request $req, array $options): Response
    {
        $db->run("UPDATE memberships SET state = 'left', approved_at = NULL, updated_at = ? WHERE channel_id = ? AND user_id = ?",
            [Clock::now(), $req->params['channelId'], $req->user['id']]);
        return Response::json(['ok' => true]);
    }

    /** The membership view one person is entitled to. Tiny, so /sync always sends all of it. */
    public static function myChannels(Db $db, string $userId): array
    {
        $rows = $db->all('SELECT c.id, c.name, c.color, mb.state, mb.approved_at FROM memberships mb
                          JOIN channels c ON c.id = mb.channel_id WHERE mb.user_id = ? ORDER BY c.name', [$userId]);
        return array_map(static fn(array $r) => [
            'channelId' => $r['id'],
            'name' => $r['name'],
            'myState' => $r['state'],
            'color' => (int) $r['color'],
            'approvedAt' => $r['approved_at'] === null ? null : Clock::iso($r['approved_at']),
        ], $rows);
    }

    public static function isApproved(Db $db, string $userId, string $channelId): bool
    {
        return $db->one("SELECT 1 FROM memberships WHERE channel_id = ? AND user_id = ? AND state = 'approved'",
            [$channelId, $userId]) !== null;
    }
}
