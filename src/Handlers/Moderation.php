<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\ApiError;
use Sane\Auth;
use Sane\Clock;
use Sane\Db;
use Sane\Request;
use Sane\Response;
use Sane\Installer;

final class Moderation
{
    public static function view(Db $db, Request $req, array $options): Response
    {
        // A removed person (username NULL) is in none of these lists.
        // previousName: the name a person changed away from in the last
        // Auth::RENAME_WAIT (Account::changeName), null otherwise.
        $since = Clock::minus(Auth::RENAME_WAIT);
        $previous = 'IF(u.name_changed_at > ?, u.previous_name, NULL) AS previousName';
        $requests = $db->all("SELECT mb.channel_id AS channelId, c.name AS channelName, u.id AS userId, u.username, $previous
                              FROM memberships mb JOIN channels c ON c.id = mb.channel_id JOIN users u ON u.id = mb.user_id
                              WHERE mb.state = 'pending' AND u.username IS NOT NULL ORDER BY mb.updated_at", [$since]);
        $rosters = [];
        foreach ($db->all('SELECT id, name FROM channels ORDER BY name') as $c) {
            $rosters[] = [
                'channelId' => $c['id'],
                'channelName' => $c['name'],
                'members' => $db->all("SELECT u.id AS userId, u.username, $previous FROM memberships mb JOIN users u ON u.id = mb.user_id
                                       WHERE mb.channel_id = ? AND mb.state = 'approved' AND u.username IS NOT NULL
                                       ORDER BY u.username", [$since, $c['id']]),
            ];
        }
        // approved: in at least one channel, so the app knows whom it may
        // offer moderation to (makeModerator's rule).
        // renameWaitHours: whole hours, rounded up, until that person may
        // change their name again; null when they may.
        $now = new \DateTimeImmutable(Clock::now(), new \DateTimeZone('UTC'));
        $people = array_map(static function (array $p) use ($now): array {
            $hours = null;
            if ($p['previousName'] !== null) {
                $until = (new \DateTimeImmutable($p['changedAt'], new \DateTimeZone('UTC')))->getTimestamp() + Auth::RENAME_WAIT;
                $hours = max(1, (int) ceil(($until - $now->getTimestamp()) / 3600));
            }
            return ['userId' => $p['userId'], 'username' => $p['username'], 'approved' => (int) $p['approved'] === 1,
                'previousName' => $p['previousName'], 'renameWaitHours' => $hours];
        }, $db->all("SELECT u.id AS userId, u.username, $previous, u.name_changed_at AS changedAt,
                        EXISTS (SELECT 1 FROM memberships mb WHERE mb.user_id = u.id AND mb.state = 'approved') AS approved
                      FROM users u WHERE u.username IS NOT NULL ORDER BY u.username", [$since]));
        return Response::json(['requests' => $requests, 'rosters' => $rosters, 'people' => $people]);
    }

    /**
     * The moderator lets a person change their name again before the 3 days
     * are over. The old name is forgotten with the wait: the lists show the
     * person under the new name alone, and the old one is free to take.
     */
    public static function allowRename(Db $db, Request $req, array $options): Response
    {
        $userId = $req->params['userId'];
        if ($db->one('SELECT 1 FROM users WHERE id = ? AND username IS NOT NULL', [$userId]) === null) {
            throw new ApiError('not_found', 'no such person', 404);
        }
        $db->run('UPDATE users SET previous_name = NULL, name_changed_at = NULL WHERE id = ?', [$userId]);
        return Response::json(['ok' => true]);
    }

    /**
     * The moderator hands moderation to someone else, after showing their
     * PIN; one with a password switches to a PIN first (409 pin_first), as
     * members keep PINs. The new moderator keeps their own PIN. One moderator
     * per community, so the caller becomes a member in the same step. Roles are read afresh on every request, so it holds
     * from the next one on, /info's moderatorName included.
     *
     * The person must still be here (not removed), not be the caller, and be
     * in at least one channel: someone who never got in has not been seen
     * by anyone.
     */
    public static function makeModerator(Db $db, Request $req, array $options): Response
    {
        // A host may turn this off (moderator_handover).
        if (!Auth::signInPolicy($options)['handover']) {
            throw new ApiError('handover_off', 'handing moderation over is turned off in this community', 403);
        }
        $userId = $req->params['userId'];
        $me = $req->user;
        // Members keep PINs, so a moderator with a password moves back to a
        // PIN first: the caller becomes a member. Before the secret is
        // looked at, so it costs no guess; read again under the lock below.
        $pinFirst = new ApiError('pin_first', 'switch to a PIN before handing over moderation', 409);
        if (($me['secret_kind'] ?? 'pin') === 'password') {
            throw $pinFirst;
        }
        $pin = Auth::secretOf($req);
        // Checked before the PIN too, so a stale list does not cost a guess.
        self::checkHandover($db, $userId, $me['id']);
        $auth = new Auth($db, $options);
        if ($auth->isLocked($me['id'], $me['addr_key'])) {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        $result = $auth->attempt($me['id'], 'pin',
            static function (array $row) use ($auth, $pin, $pinFirst): bool {
                // Thrown, not answered false: the rollback records no guess.
                if ($row['secret_kind'] === 'password') {
                    throw $pinFirst;
                }
                return $auth->matches($row, $pin);
            },
            static function (Db $db, array $row) use ($userId): void {
                // Under the caller's row lock, then the target's: removal and
                // sign-in take that one, so neither interleaves with this.
                if ($row['role'] !== 'moderator') {
                    throw new ApiError('not_moderator', 'moderator only', 403);
                }
                $db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
                self::checkHandover($db, $userId, $row['id']);
                $db->run("UPDATE users SET role = 'moderator' WHERE id = ?", [$userId]);
                $db->run("UPDATE users SET role = 'member' WHERE id = ?", [$row['id']]);
            }, $me['addr_key'], $me['token_hash']);
        if ($result === 'locked') {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        if ($result === 'wrong') {
            throw new ApiError('bad_pin', 'that is not the current pin', 403);
        }
        return Response::json(['ok' => true]);
    }

    private static function checkHandover(Db $db, string $userId, string $callerId): void
    {
        $target = $db->one('SELECT username, must_choose_pin FROM users WHERE id = ?', [$userId]);
        if ($target === null || $target['username'] === null || $userId === $callerId) {
            throw new ApiError('not_found', 'no such person', 404);
        }
        // A PIN the moderator set and still knows: the account would be the
        // moderator's in all but name (a moderator's PIN is never reset).
        if ((int) $target['must_choose_pin'] === 1) {
            throw new ApiError('target_must_choose_pin', 'they must choose their own pin first', 409);
        }
        // Anyone may be handed it, in a channel or not: the moderator knows
        // who they are handing to by other means (in person, a call). Until
        // 2026-12-04 someone in no channel was refused with not_approved.
    }

    public static function getSettings(Db $db, Request $req, array $options): Response
    {
        return Response::json(self::settingsJson($db));
    }

    /** Any subset of the three; all are validated before any is saved. */
    public static function putSettings(Db $db, Request $req, array $options): Response
    {
        $updates = [];
        if (array_key_exists('communityName', $req->json)) {
            $name = $req->str('communityName', 61);
            Installer::validateCommunityName($name);
            $updates['community_name'] = $name;
        }
        $bounds = [
            'activeChatSeconds' => ['poll_active_chat_seconds', 2, 60],
            'channelListSeconds' => ['poll_channel_list_seconds', 5, 300],
        ];
        foreach ($bounds as $field => [$key, $min, $max]) {
            if (array_key_exists($field, $req->json)) {
                $v = $req->json[$field];
                if (!is_int($v) || $v < $min || $v > $max) {
                    throw new ApiError('bad_setting', "$field must be a whole number from $min to $max", 400);
                }
                $updates[$key] = (string) $v;
            }
        }
        // First statement of the transaction is a write (A2's rule): setSetting
        // is an INSERT ... ON DUPLICATE KEY UPDATE. The answer is read inside
        // the same transaction, so it is what this request saved (measured:
        // read outside it, parallel saves answered a mix of two bodies).
        return Response::json($db->transaction(function (Db $db) use ($updates) {
            foreach ($updates as $k => $v) {
                $db->setSetting($k, $v);
            }
            return self::settingsJson($db);
        }));
    }

    private static function settingsJson(Db $db): array
    {
        return [
            'communityName' => $db->setting('community_name') ?? 'SaneChitChat',
            'activeChatSeconds' => (int) ($db->setting('poll_active_chat_seconds') ?? 4),
            'channelListSeconds' => (int) ($db->setting('poll_channel_list_seconds') ?? 15),
        ];
    }

    public static function decide(Db $db, Request $req, array $options): Response
    {
        $channelId = $req->id('channelId');
        $userId = $req->id('userId');
        $now = Clock::now();
        $current = $channelId !== null && $userId !== null
            ? $db->one('SELECT state FROM memberships WHERE channel_id = ? AND user_id = ?', [$channelId, $userId])
            : null;
        // A stale list: the request was turned away, or the person has since
        // left or been removed. Approving them from an old screen must not
        // put them back in the channel.
        if ($current === null || ($req->str('action', 16) === 'approve' && in_array($current['state'], ['left', 'kicked'], true))) {
            throw new ApiError('not_found', 'no such request', 404);
        }
        switch ($req->str('action', 16)) {
            case 'approve':
                // Not re-stamped when already approved: moving approved_at
                // forward would hide everything since the first approval.
                // The stamp is taken under the seq lock, see Messages::post.
                $db->transaction(function (Db $db) use ($channelId, $userId) {
                    $db->nextSeq();
                    // Never a removed person, whatever their membership says
                    // (second sweep L1). A plain read: removal takes the seq
                    // lock first, so under it this first consistent read is
                    // current, and a shared lock would wait behind any
                    // bcrypt on that row while every post waits on seq
                    // (review minor 1).
                    $person = $db->one('SELECT username FROM users WHERE id = ?', [$userId]);
                    if ($person === null || $person['username'] === null) {
                        throw new ApiError('not_found', 'no such request', 404);
                    }
                    $now = Clock::now();
                    // Only a pending request becomes approved. The state check
                    // above ran before this transaction, so a leave or removal
                    // committed in between must not be overwritten (measured:
                    // with `state <> 'approved'` a member who left mid-approve
                    // ended up approved).
                    $changed = $db->run("UPDATE memberships SET state = 'approved', approved_at = ?, updated_at = ?
                              WHERE channel_id = ? AND user_id = ? AND state = 'pending'",
                        [$now, $now, $channelId, $userId])->rowCount();
                    if ($changed === 0) {
                        // Lost a race: the person left, was removed or was turned
                        // away after the check above. Say so, as A3 promises;
                        // approving an already approved member stays a quiet 200.
                        $row = $db->one('SELECT state FROM memberships WHERE channel_id = ? AND user_id = ? FOR UPDATE',
                            [$channelId, $userId]);
                        if ($row === null || $row['state'] !== 'approved') {
                            throw new ApiError('not_found', 'no such request', 404);
                        }
                    }
                });
                break;
            case 'remove':
                // Only an approved member is removed. From a stale roster, a
                // person who has since left must stay left, not become kicked.
                $changed = $db->run("UPDATE memberships SET state = 'kicked', approved_at = NULL, updated_at = ?
                          WHERE channel_id = ? AND user_id = ? AND state = 'approved'",
                    [$now, $channelId, $userId])->rowCount();
                if ($changed === 0) {
                    throw new ApiError('not_found', 'no such member', 404);
                }
                break;
            case 'deny':
                // Turning a request away deletes it: asking again is a fresh
                // request. Only a pending request: from a stale list, "turn
                // away" must not delete a membership approved meanwhile.
                $changed = $db->run("DELETE FROM memberships WHERE channel_id = ? AND user_id = ? AND state = 'pending'",
                    [$channelId, $userId])->rowCount();
                if ($changed === 0) {
                    throw new ApiError('not_found', 'no such request', 404);
                }
                break;
            default:
                throw new ApiError('bad_action', 'action must be approve, deny or remove', 400);
        }
        return Response::json(['ok' => true]);
    }

    public static function resetPin(Db $db, Request $req, array $options): Response
    {
        $pin = $req->str('pin', 16);
        Auth::validatePin($pin);
        $userId = $req->params['userId'];
        $target = $db->one('SELECT role FROM users WHERE id = ? AND username IS NOT NULL', [$userId]);
        if ($target === null) {
            throw new ApiError('not_found', 'no such person', 404);
        }
        // A reset skips the old-PIN check that /me/pin makes. Allowed on the
        // moderator's own account, whoever holds an unlocked moderator phone
        // could take the community for good (audit M1).
        if ($userId === $req->user['id'] || $target['role'] === 'moderator') {
            throw new ApiError('use_change_pin', 'a moderator changes their own pin through /me/pin', 403);
        }
        $cost = isset($options['pin_cost']) ? (int) $options['pin_cost'] : null;
        // bcrypt before the lock (it is the slow part), then the swap and the
        // sign-out in one step under the row lock that sign-in holds while it
        // checks the PIN and issues its session (second sweep H1).
        $hash = Auth::hashPin($pin, $cost);
        $db->transaction(function (Db $db) use ($userId, $hash, $options) {
            $db->one('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
            // The hash first, then the flag, in one transaction: a flag without a changed
            // PIN would prompt someone whose old PIN still works.
            $db->run("UPDATE users SET pin_hash = ?, secret_kind = 'pin', must_choose_pin = 1, acct_failures = 0, acct_window_start = NULL,
                      acct_locked_until = NULL, acct_locks = 0 WHERE id = ?", [$hash, $userId]);
            $db->run('UPDATE pin_ladders SET failures = 0, locked_until = NULL, locks = 0 WHERE user_id = ?', [$userId]);
            (new Auth($db, $options))->dropSessions($userId);
        });
        return Response::json(['ok' => true]);
    }

    /**
     * Removes a person from the community (audit L18). Their sessions end,
     * every membership becomes kicked, and their name is let go: username
     * becomes NULL (sign-in can no longer match it, and someone new may take
     * it) and the old name moves to removed_name, so what they wrote still
     * shows under it until it ages out. A sign-in with the old name then
     * answers bad_credentials, like any name nobody has: the name may be
     * someone else's by then, and its own code would tell anyone which names
     * were removed. Never a moderator, the caller included: the community
     * would be left without one.
     */
    /**
     * The moderator removes a message for everyone (safety tools §2): the
     * message, its picture and its reactions go if they are still here, and
     * a marker stays for good in removed_messages, even when the purge took
     * the message already, because phones keep history forever and may
     * still hold it. The marker takes a seq, so /sync names it in
     * removedMessages on the page whose range holds it, like a removal of a
     * person. Replies quoting it keep their own words; the quote is blanked,
     * as for account deletion. Nobody is told. A repeat answers ok and
     * leaves the first marker; an id the server knows nothing of (not here,
     * not purged within the tombstone week, not in a report) is 404.
     */
    public static function removeMessage(Db $db, Request $req, array $options): Response
    {
        $msgId = $req->params['msgId'];
        // The channel the moderator's phone holds the message in, for one
        // the server knows nothing of any more (past the purge's week, or
        // its author's account deleted): phones keep history for good.
        $given = $req->id('channelId');
        $db->transaction(function (Db $db) use ($msgId, $given) {
            // First statement: the seq lock, which posts and reactions take
            // first too, so none of them lands half way through (A2).
            $seq = $db->nextSeq();
            if ($db->one('SELECT 1 FROM removed_messages WHERE id = ?', [$msgId]) !== null) {
                return; // already removed; the consumed seq is a harmless gap
            }
            // A reported message counts as known too: the author's account
            // deletion erases a message without a tombstone, and the purge's
            // tombstones last a week, but phones may hold it for good.
            $row = $db->one('SELECT channel_id FROM messages WHERE id = ? FOR UPDATE', [$msgId])
                ?? $db->one('SELECT channel_id FROM purged_messages WHERE id = ?', [$msgId])
                ?? $db->one('SELECT channel_id FROM reports WHERE msg_id = ? LIMIT 1', [$msgId])
                // Else the moderator's word for it, in a channel that exists:
                // the marker is what tells phones to delete it.
                ?? ($given === null ? null : $db->one('SELECT id AS channel_id FROM channels WHERE id = ?', [$given]));
            if ($row === null) {
                throw new ApiError('not_found', 'no such message', 404);
            }
            $db->run('INSERT INTO removed_messages (id, channel_id, removed_seq, removed_at) VALUES (?, ?, ?, ?)',
                [$msgId, $row['channel_id'], $seq, Clock::now()]);
            $db->run("UPDATE messages SET quote_sender = '', quote_snippet = '', quote_is_image = 0 WHERE quote_msg_id = ?",
                [$msgId]);
            $db->run('DELETE FROM reactions WHERE msg_id = ?', [$msgId]);
            $db->run('DELETE FROM message_images WHERE msg_id = ?', [$msgId]);
            $db->run('DELETE FROM messages WHERE id = ?', [$msgId]);
        });
        return Response::json(['ok' => true]);
    }

    /**
     * The settings row that records "also remove everything they wrote" for
     * a removed person, holding the removal's seq: /sync names them in
     * wipedUserIds in the same cursor ranges as removedUserIds, and phones
     * delete every message of theirs they hold, the history the server
     * already purged included. A settings row, not a column, so the schema
     * stays at 5; community deletion takes these rows with the rest.
     */
    public const WIPED_PREFIX = 'wiped:';

    public static function removePerson(Db $db, Request $req, array $options): Response
    {
        $userId = $req->params['userId'];
        // Only a JSON true asks for it: the box is unticked by default.
        $wipe = ($req->json['removeMessages'] ?? false) === true;
        $db->transaction(function (Db $db) use ($userId, $options, $wipe) {
            // First statement: the seq the removal is told under in /sync,
            // taken under the seq lock like a message (A2's rule).
            $seq = $db->nextSeq();
            // Under the row lock that sign-in, PIN changes and joins take, so
            // none of them interleaves with the removal.
            $target = $db->one('SELECT role, username FROM users WHERE id = ? FOR UPDATE', [$userId]);
            if ($target === null || $target['username'] === null) {
                throw new ApiError('not_found', 'no such person', 404);
            }
            if ($target['role'] === 'moderator') {
                throw new ApiError('cannot_remove_moderator', 'a moderator cannot be removed', 403);
            }
            $now = Clock::now();
            $db->run('UPDATE users SET removed_name = username, username = NULL, removed_at = ?, removed_seq = ? WHERE id = ?',
                [$now, $seq, $userId]);
            $db->run("UPDATE memberships SET state = 'kicked', approved_at = NULL, updated_at = ? WHERE user_id = ?",
                [$now, $userId]);
            (new Auth($db, $options))->dropSessions($userId);
            if ($wipe) {
                self::wipe($db, $userId, (string) $target['username'], $seq, $now);
            }
        });
        return Response::json(['ok' => true]);
    }

    /**
     * "Also remove everything they wrote", inside removePerson's transaction
     * under the seq lock: the wipe marker for phones, and every message of
     * theirs the server still holds removed as removeMessage removes one
     * (picture, reactions, a marker each, quotes in others' replies blanked).
     * A reported message of theirs gets a marker too, so Reported messages
     * shows it removed. Replies quoting something of theirs the purge
     * already took are blanked by name, as account deletion does: nobody
     * else can hold the name yet, it is let go in this same transaction.
     */
    private static function wipe(Db $db, string $userId, string $name, int $seq, string $now): void
    {
        $db->setSetting(self::WIPED_PREFIX . $userId, (string) $seq);
        $held = $db->all('SELECT id, channel_id FROM messages WHERE user_id = ? ORDER BY seq FOR UPDATE', [$userId]);
        $reported = $db->all('SELECT msg_id AS id, MIN(channel_id) AS channel_id FROM reports WHERE author_id = ? GROUP BY msg_id',
            [$userId]);
        $marked = [];
        foreach (array_merge($held, $reported) as $m) {
            if (isset($marked[$m['id']]) || $db->one('SELECT 1 AS x FROM removed_messages WHERE id = ?', [$m['id']]) !== null) {
                continue;
            }
            $marked[$m['id']] = true;
            $db->run('INSERT INTO removed_messages (id, channel_id, removed_seq, removed_at) VALUES (?, ?, ?, ?)',
                [$m['id'], $m['channel_id'], $db->nextSeq(), $now]);
        }
        $theirs = 'SELECT id FROM messages WHERE user_id = ?';
        // A derived table: MariaDB refuses a subquery on the table it updates.
        $db->run("UPDATE messages SET quote_sender = '', quote_snippet = '', quote_is_image = 0
                  WHERE user_id <> ? AND (quote_msg_id IN (SELECT id FROM ($theirs) AS t) OR quote_sender = ?)",
            [$userId, $userId, $name]);
        $db->run("DELETE FROM reactions WHERE msg_id IN ($theirs)", [$userId]);
        $db->run("DELETE FROM message_images WHERE msg_id IN ($theirs)", [$userId]);
        $db->run('DELETE FROM messages WHERE user_id = ?', [$userId]);
    }
}
