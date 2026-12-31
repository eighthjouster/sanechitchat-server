<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Auth
{
    /** Wrong PINs from one address before that address is locked out of this account. */
    public const MAX_FAILURES = 5;
    public const LOCK_SECONDS = 300;
    /**
     * A lock doubles with each consecutive one (5, 10, 20, 40 minutes) up to
     * this, and a right PIN from that address starts it again. Without a cap
     * a stranger could lock someone out for days.
     */
    public const MAX_LOCK_SECONDS = 3600;
    /**
     * Wrong PINs on one account, from every address together, within
     * ACCOUNT_WINDOW, before the account is locked on the same escalating
     * ladder for every address that has never signed in to it correctly
     * (second sweep M4, review I2). Many addresses together get about 10 an
     * hour, about 240 a day. An address that has signed in correctly within
     * KNOWN_ADDRESS_DAYS is not held by it, only by its own ladder, so no
     * number of strangers can keep the owner, or the moderator, out of a
     * network they have used.
     */
    public const ACCOUNT_FAILURES = 10;
    public const KNOWN_ADDRESS_DAYS = 90;
    public const ACCOUNT_WINDOW = 3600;
    /**
     * Sessions one person may hold; a sign-in past this drops the least
     * recently used (second sweep L8: each sign-in left a row for 90 days).
     */
    public const SESSIONS_PER_PERSON = 20;
    /**
     * Correct sign-ins per account per hour, a loose bucket: a person signs
     * in a few times a day, and a loop of correct sign-ins costs a bcrypt
     * each (second sweep L8). Checked before the PIN, so it says nothing
     * about whether a PIN is right.
     */
    public const SIGNINS_PER_HOUR = 30;
    /** A day without a wrong PIN and a ladder starts again. */
    public const LADDER_RESET_SECONDS = 86400;

    public function __construct(private readonly Db $db, private readonly array $options = []) {}

    public static function validateUsername(string $name): void
    {
        $name = trim($name, " \t\n\r"); // not PHP's default set, which eats NUL
        // Control and format characters anywhere (emoji joiners aside), or a
        // name with nothing visible in it, would mislead in every list (Text).
        if (!Text::isPrintableName($name, 40)) {
            throw new ApiError('bad_name', 'name must be 1 to 40 printable characters', 400);
        }
    }
    public static function validatePin(string $pin): void
    {
        // \z, not $: $ also matches before a final line break (second sweep L10).
        if (!preg_match('/^[0-9]{4,8}\z/', $pin)) {
            throw new ApiError('bad_pin_shape', 'pin must be 4 to 8 digits', 400);
        }
    }
    /**
     * The most bytes a password may have: bcrypt reads only the first 72,
     * so a longer one is refused rather than quietly cut.
     */
    public const MAX_PASSWORD_BYTES = 72;

    /**
     * Why [password] cannot be a password, or null when it can: at least
     * [min] characters and at most MAX_PASSWORD_BYTES bytes, taken exactly
     * as typed (nothing is trimmed: spaces and emoji are part of it), with
     * no line break or other control character, which no sign-in field
     * could send back.
     */
    public static function passwordProblem(string $password, int $min = 8): ?string
    {
        if (preg_match('/[\r\n]/', $password) === 1) {
            return "Passwords can't contain line breaks.";
        }
        if (!mb_check_encoding($password, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            return "That password has a character that can't be used.";
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            return 'That password is too long.';
        }
        if (mb_strlen($password) < $min) {
            return "Use at least $min characters.";
        }
        return null;
    }

    /** A moderator's password: see passwordProblem. */
    public static function validatePassword(string $password): void
    {
        $problem = self::passwordProblem($password);
        if ($problem !== null) {
            throw new ApiError('bad_password_shape', $problem, 400);
        }
    }

    /**
     * Whether [user] (a users row) must create a password before anything
     * else: the moderator still has a PIN where the host requires a
     * password and does not check it itself. Only POST /me/password and
     * /logout work for them until they do (App).
     */
    public static function mustChoosePassword(array $user, array $options): bool
    {
        $policy = self::signInPolicy($options);
        return ($user['role'] ?? '') === 'moderator'
            && ($user['secret_kind'] ?? 'pin') !== 'password'
            && $policy['required'] && !$policy['managed'];
    }

    /**
     * How a moderator may sign in, from the config: `moderator_sign_in`
     * ('either', the default, or 'password'), `moderator_password_check`
     * (a function the host supplies that answers whether a typed password
     * is right; when set, the moderator's stored secret is ignored and
     * cannot be changed in the app) and `moderator_handover` (true by
     * default). A password the host checks is a password required.
     *
     * @return array{required: bool, managed: bool, handover: bool}
     */
    public static function signInPolicy(array $options): array
    {
        $managed = is_callable($options['moderator_password_check'] ?? null);
        return [
            'required' => $managed || ($options['moderator_sign_in'] ?? 'either') === 'password',
            'managed' => $managed,
            'handover' => ($options['moderator_handover'] ?? true) !== false,
        ];
    }

    /**
     * The secret a request proves who it is with: the body's `password`,
     * exactly as sent (up to 200 characters, so a longer one still fails), when there is one, else the
     * PIN in [pinField] (up to 16, trimmed as before). Never both.
     */
    public static function secretOf(Request $req, string $pinField = 'pin'): string
    {
        $password = $req->raw('password', 200);
        $pin = $req->str($pinField, 16);
        if ($password !== '' && $pin !== '') {
            throw new ApiError('bad_request', 'send pin or password, not both', 400);
        }
        return $password !== '' ? $password : $pin;
    }

    /**
     * Whether [secret] is the secret of the person in [userRow] (a users
     * row). Every check of a person's PIN or password goes through here.
     * For the moderator, when the host supplies moderator_password_check,
     * that function decides and the stored hash is ignored; it is never
     * asked about anyone else.
     */
    public function matches(array $userRow, string $secret): bool
    {
        // Longer than any password can be: bcrypt would compare only the
        // first 72 bytes and let a right password with more after it in.
        if ($secret === '' || strlen($secret) > self::MAX_PASSWORD_BYTES) {
            return false;
        }
        $check = $this->options['moderator_password_check'] ?? null;
        if (($userRow['role'] ?? '') === 'moderator' && is_callable($check)) {
            return $check($secret) === true;
        }
        return password_verify($secret, $userRow['pin_hash']);
    }

    public static function hashPin(string $pin, ?int $cost = null): string
    {
        return password_hash($pin, PASSWORD_BCRYPT, ['cost' => $cost ?? 10]);
    }

    private function cost(): ?int
    {
        return isset($this->options['pin_cost']) ? (int) $this->options['pin_cost'] : null;
    }

    /**
     * [user] is a users row from userFor(), which adds the wrong-PIN counts
     * as this session sees them (wrong_unseen, wrong_own).
     */
    public static function meJson(array $user, array $options = []): array
    {
        return [
            'userId' => $user['id'],
            'username' => $user['username'],
            'isModerator' => $user['role'] === 'moderator',
            'mustChoosePin' => (int) $user['must_choose_pin'] === 1,
            // What this person signs in with: only a moderator may have a
            // password (POST /me/password).
            'secretKind' => ($user['secret_kind'] ?? 'pin') === 'password' ? 'password' : 'pin',
            // The host requires a password and this moderator has a PIN:
            // the app asks for one before anything else (mustChoosePassword).
            'mustChoosePassword' => self::mustChoosePassword($user, $options),
            // Wrong PINs tried on this account, at the sign-in screen or as
            // the current PIN on /me/pin, that nobody has acknowledged and
            // no sign-in has reported yet (table wrong_pins). In every
            // /sync, so a phone that stays signed in is told too.
            'failedSince' => (int) ($user['wrong_unseen'] ?? 0),
            // The part of failedSince this phone cannot acknowledge: tried
            // through this session, or from the address this request comes
            // from since this session began (second sweep M3). Only a right
            // PIN clears those.
            'failedPinChanges' => (int) ($user['wrong_own'] ?? 0),
            // Every wrong PIN this account has had, ever. "Got it" posts the
            // one it showed, so a stale phone cannot acknowledge wrong PINs
            // that came after what it showed (re-review Q3).
            'failedTotal' => (int) ($user['failed_total'] ?? 0),
            // Seconds until this person may change their name again, 0 when
            // they may now: the app greys out Settings' Change meanwhile.
            // Seconds rather than a time, so a phone's wrong clock does not
            // move it. /me/name checks again whatever the phone thought.
            'nameWaitSeconds' => self::nameWaitSeconds($user),
        ];
    }

    /** [user]'s wait before another change of name, in seconds; 0 when none. */
    public static function nameWaitSeconds(array $user): int
    {
        $changed = $user['name_changed_at'] ?? null;
        if ($changed === null || ($user['role'] ?? '') === 'moderator') {
            return 0;
        }
        $utc = new \DateTimeZone('UTC');
        $left = (new \DateTimeImmutable($changed, $utc))->getTimestamp() + self::RENAME_WAIT
            - (new \DateTimeImmutable(Clock::now(), $utc))->getTimestamp();
        return max(0, $left);
    }

    /** How long after a change of name the next one waits: 3 days. */
    public const RENAME_WAIT = 259200;

    /**
     * Refuses a name [exceptId] may not take although no account has it:
     * one that only looks like the moderator's (the moderator is who
     * members trust, and the unique index sees "mod\u{200D}erator" or a
     * fullwidth letter as a different name, audit L15), or one somebody
     * changed away from within RENAME_WAIT, which the moderator's lists
     * still show beside that person.
     */
    public static function refuseHeldName(Db $db, string $username, ?string $exceptId = null): void
    {
        $taken = new ApiError('name_taken', 'that name is taken', 409);
        $folded = Text::foldName($username);
        foreach ($db->all("SELECT id, username FROM users WHERE role = 'moderator'") as $mod) {
            if ($mod['id'] !== $exceptId && Text::foldName($mod['username']) === $folded) {
                throw $taken;
            }
        }
        $held = $db->one('SELECT id FROM users WHERE previous_name = ? AND name_changed_at > ? AND username IS NOT NULL
                          AND id <> ?', [$username, Clock::minus(self::RENAME_WAIT), $exceptId ?? '']);
        if ($held !== null) {
            throw $taken;
        }
    }

    public function register(string $username, string $pin): array
    {
        $username = trim($username, " \t\n\r");
        self::validateUsername($username);
        self::validatePin($pin);
        self::refuseHeldName($this->db, $username);
        $id = uuid();
        try {
            $this->db->run('INSERT INTO users (id, username, pin_hash, created_at) VALUES (?, ?, ?, ?)',
                [$id, $username, self::hashPin($pin, $this->cost()), Clock::now()]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') { // duplicate key: the UNIQUE index settles the race
                throw new ApiError('name_taken', 'that name is taken', 409);
            }
            throw $e;
        }
        $user = $this->db->one('SELECT * FROM users WHERE id = ?', [$id]);
        return $this->grant($user, $this->issue($id) ?? throw new \RuntimeException('session not issued')) + ['failedSince' => 0];
    }

    /** [secret] is a PIN or, for a moderator, a password (secretOf). */
    public function login(string $username, string $secret, string $addr = ''): array
    {
        $user = $this->db->one('SELECT * FROM users WHERE username = ?', [trim($username, " \t\n\r")]);
        $wrong = new ApiError('bad_credentials', 'name and pin do not match', 401);
        if ($user === null) {
            throw $wrong;
        }
        $failedSince = 0;
        $token = null;
        $result = $this->attempt($user['id'], 'login', fn(array $row): bool => $this->matches($row, $secret),
            function (Db $db, array $row) use (&$token, &$failedSince): void {
                // Wrong PINs since this account last signed in, so the owner
                // can be told someone has been guessing (audit A-1): all of
                // them, whatever any phone acknowledged. Reported here, so
                // they are cleared here.
                $failedSince = (int) $db->one('SELECT COUNT(*) AS n FROM wrong_pins WHERE user_id = ?', [$row['id']])['n'];
                $db->run('DELETE FROM wrong_pins WHERE user_id = ?', [$row['id']]);
                // Issued while the row lock is still held, for the hash just
                // checked: a reset or PIN change waits for this commit and then
                // drops the session, or runs first and this sign-in sees the new
                // hash. Issued after the commit, the session of a sign-in that
                // checked the old PIN landed after the reset's DELETE and kept
                // working (second sweep H1: 3 of 40 parallel trials).
                $token = $this->issue($row['id'], $row['pin_hash']);
            }, $addr);
        if ($result === 'locked') {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        if ($result === 'wrong' || $token === null) {
            throw $wrong;
        }
        $me = ['wrong_unseen' => $failedSince, 'wrong_own' => 0] + $user;
        $me['failed_total'] = $this->db->one('SELECT failed_total FROM users WHERE id = ?', [$user['id']])['failed_total'];
        return $this->grant($me, $token) + ['failedSince' => $failedSince];
    }

    /**
     * Check the lock, verify, and record the outcome as one unit under the
     * user's row lock, so parallel guesses queue behind each other and the
     * lock set by the fifth stops the sixth. An atomic counter alone is not
     * enough: each request read the lock before its bcrypt ran, so all of
     * them were evaluated (measured: 40 parallel wrong PINs, 11 x 401 with the
     * counter alone; exactly 5 x 401 with the row lock).
     *
     * Returns 'ok', 'wrong' or 'locked'. The caller throws outside the
     * transaction, so a recorded failure is never rolled back by the throw.
     * [verify] receives the locked users row, so it sees the current hash.
     * [onOk], when given, runs on 'ok' inside the same transaction, under
     * the row lock, with the Db and the locked row: what must happen only
     * while the PIN just checked is still the PIN (a session, a new hash).
     *
     * 'login' (a sign-in) and 'pin' (the current PIN on /me/pin) share one
     * budget (second sweep M3): a lock per (account, address) on an
     * escalating ladder (lockSeconds), which a right PIN from that address
     * clears and a day without wrong PINs forgets, and an account-wide lock
     * at ACCOUNT_FAILURES within ACCOUNT_WINDOW from all addresses together.
     * Per address, so one stranger cannot keep the owner, or the moderator,
     * out (second sweep M4); account-wide, so many addresses still cannot
     * guess quickly. [addr] is Throttle::addressKey of the caller and
     * [tokenHash] the session a /me/pin guess came through.
     *
     * Each wrong PIN is kept in wrong_pins for the owner to be told: until a
     * sign-in reports it, or a phone acknowledges it (Account::failedSeen),
     * which no phone can do for guesses it made itself.
     *
     * 'join' counts passcode guesses with a flat lock and deliberately does
     * not clear on success (see Channels::join).
     *
     * @return 'ok'|'wrong'|'locked'
     */
    public function attempt(string $userId, string $kind, callable $verify, ?callable $onOk = null,
        string $addr = '', ?string $tokenHash = null): string
    {
        if ($kind === 'login' || $kind === 'pin') {
            return $this->ladderAttempt($userId, $kind === 'login', $verify, $onOk, $addr, $tokenHash);
        }
        return $this->db->transaction(function (Db $db) use ($userId, $verify, $onOk): string {
            $row = $db->one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            // Removed meanwhile: not a guess, and nothing to join as.
            if ($row === null || $row['username'] === null) {
                return 'gone';
            }
            if ($row['join_locked_until'] !== null && $row['join_locked_until'] > Clock::now()) {
                return 'locked';
            }
            if ($verify($row)) {
                if ($onOk !== null) {
                    $onOk($db, $row);
                }
                return 'ok';
            }
            // The fifth failure locks and resets the count, so an expired lock
            // starts fresh. Column order matters: MariaDB assigns left to right.
            $db->run('UPDATE users
                SET join_locked_until = IF(failed_joins + 1 >= ?, ?, join_locked_until),
                    failed_joins = IF(failed_joins + 1 >= ?, 0, failed_joins + 1)
                WHERE id = ?',
                [self::MAX_FAILURES, Clock::minus(-self::LOCK_SECONDS), self::MAX_FAILURES, $userId]);
            return 'wrong';
        });
    }

    /** attempt() for a sign-in or a PIN change: the shared escalating budget. */
    private function ladderAttempt(string $userId, bool $isSignIn, callable $verify, ?callable $onOk,
        string $addr, ?string $tokenHash): string
    {
        // READ COMMITTED: every row this touches is ordered by the users row
        // lock, so it needs no gap locks. At REPEATABLE READ the locking read
        // of a missing pin_ladders key took one, and two sign-ins on
        // different accounts (different users rows) deadlocked inserting
        // into that gap: a 500, and the guess recorded nowhere (review C1:
        // 29 of 30 parallel typos from one class).
        if (!$this->db->pdo->inTransaction()) {
            $this->db->run('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
        return $this->db->transaction(function (Db $db) use ($userId, $isSignIn, $verify, $onOk, $addr, $tokenHash): string {
            $row = $db->one('SELECT * FROM users WHERE id = ? FOR UPDATE', [$userId]);
            $now = Clock::now();
            // Removed after the caller looked the name up: answered like a
            // name nobody has, and not counted as a guess (pass-2 review P3).
            if ($row === null || $row['username'] === null) {
                return 'wrong';
            }
            // Under the users row lock, which every writer of these rows holds.
            $ladder = $db->one('SELECT * FROM pin_ladders WHERE user_id = ? AND addr = ? FOR UPDATE', [$userId, $addr]);
            if (self::lockedFor($row, $ladder, $now)) {
                return 'locked'; // not a guess: the PIN was never looked at
            }
            $signinsFresh = $row['signins_window_start'] === null || $row['signins_window_start'] < Clock::minus(3600, $now);
            if ($isSignIn && !$signinsFresh && (int) $row['signins'] >= self::SIGNINS_PER_HOUR) {
                return 'locked'; // before the PIN is looked at: not a guess, and no hint
            }
            if ($verify($row)) {
                if ($isSignIn) {
                    $db->run('UPDATE users SET signins = ?, signins_window_start = ? WHERE id = ?',
                        $signinsFresh ? [1, $now, $userId] : [(int) $row['signins'] + 1, $row['signins_window_start'], $userId]);
                }
                // A right PIN from here clears this address's ladder and
                // remembers it as known (review I2). The account-wide lock
                // is a rate and is left to run out.
                $db->run('INSERT INTO pin_ladders (user_id, addr, failures, locked_until, locks, failed_at, ok_at) VALUES (?, ?, 0, NULL, 0, NULL, ?)
                          ON DUPLICATE KEY UPDATE failures = 0, locked_until = NULL, locks = 0, ok_at = VALUES(ok_at)',
                    [$userId, $addr, $now]);
                if (!$isSignIn) {
                    // Knowing the PIN clears what this session itself tried;
                    // a sign-in reports and clears all of it (login()).
                    $session = $db->one('SELECT created_at FROM sessions WHERE token_hash = ?', [(string) $tokenHash]);
                    $db->run('DELETE FROM wrong_pins WHERE user_id = ? AND ' . self::OWN_GUESS, [$userId, $tokenHash, $addr,
                        $session['created_at'] ?? $now]);
                }
                if ($onOk !== null) {
                    $onOk($db, $row);
                }
                return 'ok';
            }
            // This address: an old attack must not leave the owner on
            // hour-long locks for their own typos weeks later.
            $quiet = $ladder === null || $ladder['failed_at'] === null
                || $ladder['failed_at'] < Clock::minus(self::LADDER_RESET_SECONDS, $now);
            $failures = ($quiet ? 0 : (int) $ladder['failures']) + 1;
            $locks = $quiet ? 0 : (int) $ladder['locks'];
            $lock = null;
            if ($failures >= self::MAX_FAILURES) {
                $lock = Clock::minus(-self::lockSeconds($locks), $now);
                $failures = 0;
                $locks++;
            }
            $db->run('INSERT INTO pin_ladders (user_id, addr, failures, locked_until, locks, failed_at) VALUES (?, ?, ?, ?, ?, ?)
                      ON DUPLICATE KEY UPDATE failures = VALUES(failures), locked_until = COALESCE(VALUES(locked_until), locked_until),
                        locks = VALUES(locks), failed_at = VALUES(failed_at)',
                [$userId, $addr, $failures, $lock, $locks, $now]);
            // The account: a count within its window, a lock at the
            // threshold, the same escalation, forgotten after a quiet day.
            $acctQuiet = $row['acct_failed_at'] === null || $row['acct_failed_at'] < Clock::minus(self::LADDER_RESET_SECONDS, $now);
            $fresh = $row['acct_window_start'] === null || $row['acct_window_start'] < Clock::minus(self::ACCOUNT_WINDOW, $now);
            $acctFailures = ($fresh ? 0 : (int) $row['acct_failures']) + 1;
            $acctStart = $fresh ? $now : $row['acct_window_start'];
            $acctLocks = $acctQuiet ? 0 : (int) $row['acct_locks'];
            $acctLock = null;
            if ($acctFailures >= self::ACCOUNT_FAILURES) {
                $acctLock = Clock::minus(-self::lockSeconds($acctLocks), $now);
                $acctFailures = 0;
                $acctStart = null;
                $acctLocks++;
            }
            $db->run('UPDATE users SET acct_failures = ?, acct_window_start = ?, acct_locked_until = COALESCE(?, acct_locked_until),
                      acct_locks = ?, acct_failed_at = ?, failed_total = failed_total + 1 WHERE id = ?',
                [$acctFailures, $acctStart, $acctLock, $acctLocks, $now, $userId]);
            $db->run('INSERT INTO wrong_pins (user_id, n, addr, token_hash, at) VALUES (?, ?, ?, ?, ?)',
                [$userId, (int) $row['failed_total'] + 1, $addr, $tokenHash, $now]);
            return 'wrong';
        });
    }

    /**
     * Whether [user] (a users row) may not try a PIN from the address whose
     * pin_ladders row is [ladder] (null: none yet): that address's own lock,
     * or the account-wide one unless the address is known (review I2).
     */
    public static function lockedFor(array $user, ?array $ladder, string $now): bool
    {
        if ($ladder !== null && $ladder['locked_until'] !== null && $ladder['locked_until'] > $now) {
            return true;
        }
        $known = $ladder !== null && $ladder['ok_at'] !== null
            && $ladder['ok_at'] >= Clock::minus(self::KNOWN_ADDRESS_DAYS * 86400, $now);
        return !$known && $user['acct_locked_until'] !== null && $user['acct_locked_until'] > $now;
    }

    /**
     * Whether a PIN from [addr] on [userId] would be refused as locked now:
     * a plain read, for a cheap refusal before paying for bcrypt (the
     * locked transaction still decides).
     */
    public function isLocked(string $userId, string $addr): bool
    {
        $user = $this->db->one('SELECT acct_locked_until FROM users WHERE id = ?', [$userId]);
        $ladder = $this->db->one('SELECT locked_until, ok_at FROM pin_ladders WHERE user_id = ? AND addr = ?', [$userId, $addr]);
        return $user !== null && self::lockedFor($user, $ladder, Clock::now());
    }

    /**
     * A wrong_pins row the session in question made: through its token, or
     * from the address the request comes from since the session began.
     * Parameters: token hash, address, session start.
     */
    public const OWN_GUESS = '((token_hash <=> ?) OR (addr = ? AND at >= ?))';

    /**
     * Clears every lock on [name]'s account: sign-in and PIN-change locks at
     * every address, the account-wide one, and the join lock. For a host
     * whose moderator is locked out (bin/unlock.php). False when no one has
     * that name.
     */
    public static function unlock(Db $db, string $name): bool
    {
        return $db->transaction(function (Db $db) use ($name): bool {
            $row = $db->one('SELECT id FROM users WHERE username = ? FOR UPDATE', [trim($name, " \t\n\r")]);
            if ($row === null) {
                return false;
            }
            self::clearLocks($db, $row['id']);
            return true;
        });
    }

    /** Clears every lock on one account. Locks only: the addresses it has signed in from stay known. */
    private static function clearLocks(Db $db, string $userId): void
    {
        $db->run('UPDATE pin_ladders SET failures = 0, locked_until = NULL, locks = 0 WHERE user_id = ?', [$userId]);
        $db->run('UPDATE users SET acct_failures = 0, acct_window_start = NULL, acct_locked_until = NULL, acct_locks = 0,
                  failed_joins = 0, join_locked_until = NULL, signins = 0, signins_window_start = NULL WHERE id = ?', [$userId]);
    }

    /**
     * A host's reset of the moderator's sign-in: [secret] (a 4-digit PIN or a
     * password, by [kind]) replaces whatever the moderator had, every lock is
     * cleared, and every phone signed in as the moderator is signed out.
     * Throws RuntimeException('no moderator') when the community has none.
     */
    public static function setModeratorSecret(Db $db, string $secret, string $kind, ?int $cost = null): void
    {
        if ($kind === 'pin') {
            Installer::validateModeratorPin($secret);
        } elseif ($kind === 'password') {
            self::validatePassword($secret);
        } else {
            throw new \InvalidArgumentException('kind is pin or password');
        }
        $db->transaction(function (Db $db) use ($secret, $kind, $cost): void {
            $row = $db->one("SELECT id FROM users WHERE role = 'moderator' ORDER BY created_at LIMIT 1 FOR UPDATE");
            if ($row === null) {
                throw new \RuntimeException('no moderator');
            }
            $db->run('UPDATE users SET pin_hash = ?, secret_kind = ? WHERE id = ?', [self::hashPin($secret, $cost), $kind, $row['id']]);
            self::clearLocks($db, $row['id']);
            $db->run('DELETE FROM sessions WHERE user_id = ?', [$row['id']]);
            $db->run('DELETE FROM wrong_pins WHERE user_id = ?', [$row['id']]);
        });
    }

    /** Signs the moderator out of every phone; nothing else changes. */
    public static function signOutModerator(Db $db): void
    {
        $db->run("DELETE FROM sessions WHERE user_id IN (SELECT id FROM (SELECT id FROM users WHERE role = 'moderator') m)");
    }

    /** The length of a sign-in or PIN-change lock after [previous] consecutive ones. */
    public static function lockSeconds(int $previous): int
    {
        return min(self::LOCK_SECONDS * (2 ** min($previous, 10)), self::MAX_LOCK_SECONDS);
    }

    public function grant(array $user, string $token): array
    {
        return ['token' => $token, 'me' => self::meJson($user, $this->options)];
    }

    /**
     * A new session for [userId], or null when [pinHash] is given and is no
     * longer that person's PIN hash (or they were removed): the insert is
     * conditional on the hash a sign-in checked, so no session is ever made
     * for a PIN a reset or change has replaced (second sweep H1). Sign-in
     * also issues under the row lock; this is the second guard.
     */
    public function issue(string $userId, ?string $pinHash = null): ?string
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = Clock::now();
        $inserted = $this->db->run('INSERT INTO sessions (token_hash, user_id, created_at, last_seen_at)
            SELECT ?, id, ?, ? FROM users WHERE id = ? AND username IS NOT NULL AND (? IS NULL OR pin_hash = ?)',
            [hash('sha256', $token), $now, $now, $userId, $pinHash, $pinHash])->rowCount();
        if ($inserted !== 1) {
            return null;
        }
        // At most SESSIONS_PER_PERSON: the least recently used go.
        $stale = array_column($this->db->all('SELECT token_hash FROM sessions WHERE user_id = ?
            ORDER BY last_seen_at DESC, created_at DESC LIMIT 1000 OFFSET ' . self::SESSIONS_PER_PERSON, [$userId]), 'token_hash');
        if ($stale !== []) {
            $this->db->run('DELETE FROM sessions WHERE token_hash IN (' . implode(',', array_fill(0, count($stale), '?')) . ')', $stale);
        }
        return $token;
    }

    /**
     * The users row for [token], or null. [addr] is the caller's address
     * key: the row also carries the wrong-PIN counts as this session sees
     * them (meJson), its token hash and its start.
     */
    public function userFor(?string $token, string $addr = ''): ?array
    {
        if ($token === null || $token === '') {
            return null;
        }
        $h = hash('sha256', $token);
        $user = $this->db->one(
            'SELECT u.*, s.last_seen_at AS session_seen_at, s.created_at AS session_created_at
             FROM sessions s JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = ? AND u.username IS NOT NULL', [$h]);
        // A removed person (username NULL) has no session that works, even
        // one a sign-in racing the removal issued after dropSessions (pass-2
        // review P3); /sync would otherwise send me.username null.
        if ($user !== null) {
            // At most once an hour: it only has to tell an idle session (see
            // Purge) from a live one, and a write on every poll was about one
            // every four seconds per open phone (audit L7).
            if ($user['session_seen_at'] < Clock::minus(3600)) {
                $this->db->run('UPDATE sessions SET last_seen_at = ? WHERE token_hash = ?', [Clock::now(), $h]);
            }
            unset($user['session_seen_at']);
            $user['token_hash'] = $h;
            $user['addr_key'] = $addr;
            $counts = $this->db->one('SELECT COUNT(*) AS seen, COALESCE(SUM(' . self::OWN_GUESS . '), 0) AS own
                FROM wrong_pins WHERE user_id = ?', [$h, $addr, $user['session_created_at'], $user['id']]);
            $user['wrong_unseen'] = (int) $counts['seen'];
            $user['wrong_own'] = (int) $counts['own'];
        }
        return $user;
    }

    public function dropSessions(string $userId, ?string $exceptTokenHash = null): void
    {
        if ($exceptTokenHash === null) {
            $this->db->run('DELETE FROM sessions WHERE user_id = ?', [$userId]);
        } else {
            $this->db->run('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?', [$userId, $exceptTokenHash]);
        }
    }

    public function revoke(string $tokenHash): void
    {
        $this->db->run('DELETE FROM sessions WHERE token_hash = ?', [$tokenHash]);
    }
}
