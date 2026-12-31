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
use Sane\Throttle;

final class Account
{
    public static function register(Db $db, Request $req, array $options): Response
    {
        $throttle = new Throttle($db);
        $key = 'register:' . Throttle::addressKey($req->remoteAddr);
        // Every attempt counts, before any work: a refused one (a taken name
        // costs a bcrypt hash) must not get past the one limit there is (audit
        // L4), and the count is taken with the check, so a parallel burst
        // cannot slip past it either (pass-1 review m2).
        $throttle->take($key, Throttle::REGISTER_PER_HOUR, 3600, lockSeconds: 3600);
        return Response::json((new Auth($db, $options))->register($req->str('username', 80), $req->str('pin', 16)));
    }

    /**
     * Whether a name could be registered now, asked before the PIN step so a
     * taken name is said at once (UI simplification item 16). `{available:
     * true}`, or the same refusals as register: 409 name_taken (in use, held
     * after a change of name, or like the moderator's), 400 bad_name. Says
     * nothing a refused registration did not; registering checks again.
     */
    public static function checkName(Db $db, Request $req, array $options): Response
    {
        $throttle = new Throttle($db);
        $throttle->take('namecheck:' . Throttle::addressKey($req->remoteAddr),
            Throttle::NAME_CHECKS_PER_HOUR, 3600, lockSeconds: 3600);
        $username = trim($req->str('username', 80), " \t\n\r");
        Auth::validateUsername($username);
        if ($db->one('SELECT 1 AS x FROM users WHERE username = ?', [$username]) !== null) {
            throw new ApiError('name_taken', 'that name is taken', 409);
        }
        Auth::refuseHeldName($db, $username);
        return Response::json(['available' => true]);
    }

    public static function login(Db $db, Request $req, array $options): Response
    {
        // Per address as well as per account: one machine must not spread
        // its guesses over many accounts (audit A-1). Only wrong PINs and
        // unknown names count; a refusal while locked is not a guess. The
        // slot is taken before the PIN is checked, so a parallel burst is
        // held to the limit too, and handed back unless the PIN was wrong.
        $throttle = new Throttle($db);
        $key = 'login:' . Throttle::addressKey($req->remoteAddr);
        $throttle->take($key, Throttle::LOGIN_FAILURES, Throttle::LOGIN_WINDOW, Throttle::LOGIN_WINDOW);
        $wrong = false;
        try {
            // {username, pin} or {username, password} (a moderator's).
            return Response::json((new Auth($db, $options))->login($req->str('username', 80), Auth::secretOf($req),
                Throttle::addressKey($req->remoteAddr)));
        } catch (\Throwable $e) {
            // A wrong PIN keeps its slot, and so does anything that failed
            // on the way (review C1: a 500 must not be a free guess).
            $wrong = !($e instanceof ApiError) || $e->errorCode === 'bad_credentials';
            throw $e;
        } finally {
            if (!$wrong) {
                $throttle->giveBack($key, Throttle::LOGIN_FAILURES);
            }
        }
    }

    public static function logout(Db $db, Request $req, array $options): Response
    {
        (new Auth($db, $options))->revoke($req->user['token_hash']);
        return Response::json(['ok' => true]);
    }

    /**
     * A new PIN, after the current one. The current secret may be a
     * password (up to 200 characters, exactly as typed), and the new PIN
     * replaces it: secret_kind goes back to 'pin'. Not while the host
     * requires (403 password_required) or checks (403 password_managed) the
     * moderator's password.
     */
    public static function changePin(Db $db, Request $req, array $options): Response
    {
        $auth = new Auth($db, $options);
        $isModerator = $req->user['role'] === 'moderator';
        if ($isModerator) {
            self::refuseManaged($options);
            if (Auth::signInPolicy($options)['required']) {
                throw new ApiError('password_required', 'the moderator signs in with a password here', 403);
            }
        }
        $newPin = $req->str('newPin', 16);
        Auth::validatePin($newPin);
        // A stolen signed-in phone must not get unlimited guesses at the PIN
        // here: wrong guesses lock PIN changes on the same escalating ladder
        // as sign-ins, but their own one, and the owner is told of them in a
        // count this session cannot acknowledge away (Auth::attempt).
        // How to read it is decided under the lock, by the row's secret_kind:
        // a password exactly as sent, up to 200; a PIN trimmed, up to 16.
        $oldPin = $req->str('oldPin', 16);
        $oldRaw = $req->raw('oldPin', 200);
        // The new hash before the lock (bcrypt is the slow part); then the
        // check of the current PIN, the swap and the sign-out of every other
        // session in one step under the row lock that sign-in holds while it
        // checks the PIN and issues its session (second sweep H1).
        $cost = isset($options['pin_cost']) ? (int) $options['pin_cost'] : null;
        // A locked caller is refused before the bcrypt below, as it was
        // before the hash moved ahead of the lock (review minor 2).
        if ($auth->isLocked($req->user['id'], $req->user['addr_key'])) {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        $newHash = Auth::hashPin($newPin, $cost);
        $result = $auth->attempt($req->user['id'], 'pin',
            // A password is compared exactly as sent, a PIN trimmed as ever.
            static fn(array $row) => $auth->matches($row, $row['secret_kind'] === 'password' ? $oldRaw : $oldPin),
            static function (Db $db, array $row) use ($auth, $req, $newHash): void {
                $db->run("UPDATE users SET pin_hash = ?, secret_kind = 'pin', must_choose_pin = 0 WHERE id = ?", [$newHash, $row['id']]);
                $auth->dropSessions($row['id'], $req->user['token_hash']);
            }, $req->user['addr_key'], $req->user['token_hash']);
        if ($result === 'locked') {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        if ($result === 'wrong') {
            throw new ApiError('bad_pin', 'that is not the current pin', 403);
        }
        return Response::json(['ok' => true]);
    }

    /**
     * The moderator signs in with a password from now on, instead of their
     * PIN or the password they had: {current, newPassword}, where current is
     * the present PIN or password. On the same guess budget as /me/pin, and
     * like it, signs out every other session. Members keep PINs.
     */
    public static function changePassword(Db $db, Request $req, array $options): Response
    {
        if ($req->user['role'] !== 'moderator') {
            throw new ApiError('moderator_only', 'only the moderator may sign in with a password', 403);
        }
        self::refuseManaged($options);
        $auth = new Auth($db, $options);
        // One character over the limit, so a longer one is refused, not cut.
        $newPassword = $req->raw('newPassword', 201);
        Auth::validatePassword($newPassword);
        $current = $req->str('current', 200);
        $currentRaw = $req->raw('current', 200);
        // Refused before the bcrypt, as /me/pin is.
        if ($auth->isLocked($req->user['id'], $req->user['addr_key'])) {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        $cost = isset($options['pin_cost']) ? (int) $options['pin_cost'] : null;
        $newHash = Auth::hashPin($newPassword, $cost);
        // The check, the swap and the sign-out of every other session in one
        // step under the row lock, as changePin does (second sweep H1).
        $result = $auth->attempt($req->user['id'], 'pin',
            static fn(array $row) => $auth->matches($row, $row['secret_kind'] === 'password' ? $currentRaw : $current),
            static function (Db $db, array $row) use ($auth, $req, $newHash): void {
                // Handed over since the request was checked.
                if ($row['role'] !== 'moderator') {
                    throw new ApiError('moderator_only', 'only the moderator may sign in with a password', 403);
                }
                $db->run("UPDATE users SET pin_hash = ?, secret_kind = 'password', must_choose_pin = 0 WHERE id = ?",
                    [$newHash, $row['id']]);
                $auth->dropSessions($row['id'], $req->user['token_hash']);
            }, $req->user['addr_key'], $req->user['token_hash']);
        if ($result === 'locked') {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        if ($result === 'wrong') {
            throw new ApiError('bad_pin', 'that is not the current pin or password', 403);
        }
        return Response::json(['ok' => true]);
    }

    /** 403 password_managed when the host checks the moderator's password: nothing to change here. */
    private static function refuseManaged(array $options): void
    {
        if (Auth::signInPolicy($options)['managed']) {
            throw new ApiError('password_managed', 'the password is managed by the community\'s host', 403);
        }
    }

    /**
     * The caller takes another name, which is what they sign in with from
     * then on; their sessions carry on. The old name is kept beside them
     * (users.previous_name) for Auth::RENAME_WAIT, 3 days: the moderator's
     * lists show it, nobody else can take it, and the person cannot change
     * again (`409 name_wait`) unless the moderator lets them
     * (Moderation::allowRename). The moderator's own change has no wait
     * and keeps nothing: there is nobody to let them.
     */
    public static function changeName(Db $db, Request $req, array $options): Response
    {
        $name = $req->str('username', 80);
        Auth::validateUsername($name);
        $id = $req->user['id'];
        return Response::json($db->transaction(static function (Db $db) use ($name, $id): array {
            $row = $db->one('SELECT username, role, name_changed_at FROM users WHERE id = ? FOR UPDATE', [$id]);
            if ($row === null || $row['username'] === null) {
                throw new ApiError('unauthorized', 'sign in again', 401);
            }
            if ($row['username'] === $name) {
                throw new ApiError('same_name', 'that is the name you have', 409);
            }
            $member = $row['role'] !== 'moderator';
            if ($member && $row['name_changed_at'] !== null
                && $row['name_changed_at'] > Clock::minus(Auth::RENAME_WAIT)) {
                throw new ApiError('name_wait', 'a name can be changed once in 3 days', 409);
            }
            Auth::refuseHeldName($db, $name, $id);
            try {
                $db->run('UPDATE users SET previous_name = ?, name_changed_at = ?, username = ? WHERE id = ?',
                    [$member ? $row['username'] : null, $member ? Clock::now() : null, $name, $id]);
            } catch (\PDOException $e) {
                if ($e->getCode() === '23000') { // someone has it: the UNIQUE index says so
                    throw new ApiError('name_taken', 'that name is taken', 409);
                }
                throw $e;
            }
            return ['username' => $name];
        }));
    }

    /**
     * The owner has seen wrong PINs up to [total], the running total
     * (me.failedTotal) their phone showed. Those up to it are cleared, so a
     * stale phone cannot take away wrong PINs that arrived after what it
     * showed (re-review Q3), except the ones this phone may have made
     * itself: tried through this session, or from this request's address
     * since this session began (Auth::OWN_GUESS). A stolen signed-in phone
     * must not be able to guess and then hide it from the owner (second
     * sweep M3); only a right PIN clears those.
     */
    public static function failedSeen(Db $db, Request $req, array $options): Response
    {
        $total = $req->json['total'] ?? null;
        if (!is_int($total) || $total < 0) {
            throw new ApiError('bad_count', 'total must be a whole number, 0 or more', 400);
        }
        $u = $req->user;
        $db->run('DELETE FROM wrong_pins WHERE user_id = ? AND n <= ? AND NOT ' . Auth::OWN_GUESS,
            [$u['id'], $total, $u['token_hash'], $u['addr_key'], $u['session_created_at']]);
        return Response::json(['ok' => true]);
    }

    /**
     * The caller deletes their own account, for good, after showing their
     * PIN (App Store 5.1.1(v)). Nothing of theirs is kept, not even the
     * name, so someone new may take it at once: their users row, sessions,
     * memberships, PIN ladders and wrong PINs, their reactions, and their
     * messages with their pictures (and the reactions to those). What
     * other phones already received stays there; that is said in the
     * privacy policy.
     *
     * Never the moderator: the community would be left without one. The
     * app sends the moderator to Community::delete instead, or to hand
     * moderation over first.
     */
    public static function deleteMe(Db $db, Request $req, array $options): Response
    {
        if ($req->user['role'] === 'moderator') {
            throw new ApiError('moderator_deletes_community', 'the moderator deletes the community instead', 409);
        }
        $pin = Auth::secretOf($req);
        $auth = new Auth($db, $options);
        // The same guess budget as /me/pin: a stolen signed-in phone must not
        // get free guesses at the PIN here either.
        if ($auth->isLocked($req->user['id'], $req->user['addr_key'])) {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        $result = $auth->attempt($req->user['id'], 'pin',
            static fn(array $row) => $auth->matches($row, $pin),
            static function (Db $db, array $row): void {
                // Read again under the row lock: a handover that landed since
                // the request was checked makes this person the moderator.
                if ($row['role'] === 'moderator') {
                    throw new ApiError('moderator_deletes_community', 'the moderator deletes the community instead', 409);
                }
                // The seq lock, after the users row lock, as Community::delete
                // takes them: every post and reaction takes it first, so none
                // of theirs lands after the erase below.
                $db->nextSeq();
                self::erase($db, $row['id'], $row['username']);
            }, $req->user['addr_key'], $req->user['token_hash']);
        if ($result === 'locked') {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        if ($result === 'wrong') {
            throw new ApiError('bad_pin', 'that is not the current pin', 403);
        }
        return Response::json(['ok' => true]);
    }

    /**
     * Every row that is [userId]'s, inside the caller's transaction, under the
     * seq lock. Children before parents, so a row is never left pointing at
     * one that is gone. Replies others wrote to them keep their own words,
     * but not the copy of theirs: the quoted name and snippet are blanked,
     * by message id, and by name for quotes of messages already purged.
     */
    private static function erase(Db $db, string $userId, string $username): void
    {
        $theirs = 'SELECT id FROM messages WHERE user_id = ?';
        // A derived table: MariaDB refuses a subquery on the table it updates.
        $db->run("UPDATE messages SET quote_sender = '', quote_snippet = '', quote_is_image = 0
                  WHERE user_id <> ? AND (quote_msg_id IN (SELECT id FROM ($theirs) AS t) OR quote_sender = ?)",
            [$userId, $userId, $username]);
        $db->run("DELETE FROM reactions WHERE user_id = ? OR msg_id IN ($theirs)", [$userId, $userId]);
        $db->run("DELETE FROM message_images WHERE msg_id IN ($theirs)", [$userId]);
        $db->run('DELETE FROM messages WHERE user_id = ?', [$userId]);
        $db->run('DELETE FROM memberships WHERE user_id = ?', [$userId]);
        $db->run('DELETE FROM sessions WHERE user_id = ?', [$userId]);
        $db->run('DELETE FROM pin_ladders WHERE user_id = ?', [$userId]);
        $db->run('DELETE FROM wrong_pins WHERE user_id = ?', [$userId]);
        $db->run('DELETE FROM users WHERE id = ?', [$userId]);
    }

    public static function keepPin(Db $db, Request $req, array $options): Response
    {
        $db->run('UPDATE users SET must_choose_pin = 0 WHERE id = ?', [$req->user['id']]);
        return Response::json(['ok' => true]);
    }
}
