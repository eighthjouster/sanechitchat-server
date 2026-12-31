<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Schema
{
    public const VERSION = 8;
    public const TABLES = ['reports', 'removed_messages', 'reactions', 'message_images', 'messages', 'purged_messages', 'memberships',
        'channels', 'sessions', 'attempts', 'pin_ladders', 'wrong_pins', 'users', 'settings'];

    /**
     * Ids (and token hashes) compare byte for byte: under the tables'
     * utf8mb4_unicode_ci an upper-case id matched in SQL but not in PHP or
     * on the phones (audit L1). Names are unique ignoring case and accents,
     * under utf8mb4_unicode_520_ci (UCA 5.2): the tables' unicode_ci (UCA
     * 4.0) weighs every emoji the same, so "Ana 🐱" and "Ana 🐶" collided.
     * MariaDB 10.0 and MySQL 5.6 have it.
     *
     * A person the moderator removed keeps their row (their messages still
     * show for their 24 hours) with username NULL and the old name in
     * removed_name: a UNIQUE index allows any number of NULLs, so the name
     * is free for someone new, and no sign-in can match it (audit L18).
     * removed_seq is the seq the removal took, so /sync can name removals
     * in the same cursor ranges as messages (re-review Q1, Q2). Added to
     * schema 3 itself, without a version bump: no install exists beyond the
     * dev databases, which fixture.php resets.
     *
     * Schema 7: previous_name and name_changed_at, set when a member
     * changes their own name (Account::changeName) and cleared when the
     * moderator lets them change again. For Auth::RENAME_WAIT after
     * name_changed_at the moderator is shown the old name, the person
     * cannot change again, and nobody else can take the old name.
     *
     * Schema 8: secret_kind, whether pin_hash holds the hash of a PIN or of
     * a password. Only a moderator may have a password (Auth::secretOf,
     * POST /me/password); everyone else, and everyone already there when
     * the column came, has 'pin'.
     */
    /** Table name => its CREATE TABLE IF NOT EXISTS, so Migrate can make only the new ones. */
    public static function statements(): array
    {
        return [
            'settings' => "CREATE TABLE IF NOT EXISTS settings (k VARCHAR(64) PRIMARY KEY, value TEXT NOT NULL)
             ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'users' => "CREATE TABLE IF NOT EXISTS users (
               id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
               username VARCHAR(40) COLLATE utf8mb4_unicode_520_ci NULL UNIQUE,
               pin_hash VARCHAR(255) NOT NULL,
               secret_kind ENUM('pin','password') NOT NULL DEFAULT 'pin',
               role ENUM('member','moderator') NOT NULL DEFAULT 'member',
               must_choose_pin TINYINT(1) NOT NULL DEFAULT 0,
               failed_joins INT NOT NULL DEFAULT 0,
               join_locked_until DATETIME(6) NULL,
               acct_failures INT NOT NULL DEFAULT 0,
               acct_window_start DATETIME(6) NULL,
               acct_locked_until DATETIME(6) NULL,
               acct_locks INT NOT NULL DEFAULT 0,
               acct_failed_at DATETIME(6) NULL,
               failed_total INT NOT NULL DEFAULT 0,
               signins INT NOT NULL DEFAULT 0,
               signins_window_start DATETIME(6) NULL,
               removed_name VARCHAR(40) COLLATE utf8mb4_unicode_520_ci NULL,
               removed_at DATETIME(6) NULL,
               removed_seq BIGINT NULL,
               previous_name VARCHAR(40) COLLATE utf8mb4_unicode_520_ci NULL,
               name_changed_at DATETIME(6) NULL,
               created_at DATETIME(6) NOT NULL,
               INDEX (removed_seq),
               INDEX (removed_at)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            // Sign-in and PIN-change guesses per (account, address): the
            // escalating lock of Auth::attempt (second sweep M4), and ok_at,
            // the last right PIN from there, which exempts the address from
            // the account-wide lock (review I2). addr is Throttle::addressKey.
            'pin_ladders' => "CREATE TABLE IF NOT EXISTS pin_ladders (
               user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               addr VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               failures INT NOT NULL DEFAULT 0,
               locked_until DATETIME(6) NULL,
               locks INT NOT NULL DEFAULT 0,
               failed_at DATETIME(6) NULL,
               ok_at DATETIME(6) NULL,
               PRIMARY KEY (user_id, addr)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            // Each wrong PIN not yet told to the owner: n is the account's
            // running number (users.failed_total), and where it came from
            // decides which phone may acknowledge it (second sweep M3).
            'wrong_pins' => "CREATE TABLE IF NOT EXISTS wrong_pins (
               user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               n INT NOT NULL,
               addr VARCHAR(120) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
               at DATETIME(6) NOT NULL,
               PRIMARY KEY (user_id, n),
               INDEX (at)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'attempts' => "CREATE TABLE IF NOT EXISTS attempts (
               k VARCHAR(120) PRIMARY KEY,
               count INT NOT NULL DEFAULT 0,
               window_start DATETIME(6) NOT NULL,
               locked_until DATETIME(6) NULL
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'sessions' => "CREATE TABLE IF NOT EXISTS sessions (
               token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
               user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               created_at DATETIME(6) NOT NULL,
               last_seen_at DATETIME(6) NOT NULL,
               INDEX (user_id),
               INDEX (last_seen_at)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'channels' => "CREATE TABLE IF NOT EXISTS channels (
               id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
               name VARCHAR(80) COLLATE utf8mb4_unicode_520_ci NOT NULL UNIQUE,
               passcode_hash VARCHAR(255) NOT NULL,
               color TINYINT UNSIGNED NOT NULL DEFAULT 1,
               created_at DATETIME(6) NOT NULL
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'memberships' => "CREATE TABLE IF NOT EXISTS memberships (
               channel_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               state ENUM('pending','approved','kicked','left') NOT NULL,
               approved_at DATETIME(6) NULL,
               updated_at DATETIME(6) NOT NULL,
               PRIMARY KEY (channel_id, user_id),
               INDEX (user_id)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'messages' => "CREATE TABLE IF NOT EXISTS messages (
               id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
               seq BIGINT NOT NULL,
               channel_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               kind ENUM('text','image','reply') NOT NULL,
               body TEXT NOT NULL,
               quote_msg_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
               quote_sender VARCHAR(40) NULL,
               quote_snippet VARCHAR(512) NULL,
               quote_is_image TINYINT(1) NULL,
               thumb MEDIUMTEXT NULL,
               sent_at DATETIME(6) NOT NULL,
               received_at DATETIME(6) NOT NULL,
               UNIQUE (seq),
               INDEX (channel_id, received_at),
               INDEX (received_at)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'message_images' => "CREATE TABLE IF NOT EXISTS message_images (
               msg_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
               data MEDIUMBLOB NOT NULL
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            // Ids of purged messages, for a week, so a late retry is a
            // duplicate and not a new message (second sweep L6).
            'purged_messages' => "CREATE TABLE IF NOT EXISTS purged_messages (
               id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
               channel_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               purged_at DATETIME(6) NOT NULL,
               INDEX (purged_at)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'reactions' => "CREATE TABLE IF NOT EXISTS reactions (
               msg_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               seq BIGINT NOT NULL,
               slug VARCHAR(16) NOT NULL,
               updated_at DATETIME(6) NOT NULL,
               PRIMARY KEY (msg_id, user_id),
               UNIQUE (seq)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            // Schema 5: messages the moderator removed, kept for good (ids
            // only), so a phone away for weeks still learns of a removal
            // in /sync, in the same cursor ranges as messages; and a resend
            // of one is a duplicate, never stored again.
            'removed_messages' => "CREATE TABLE IF NOT EXISTS removed_messages (
               id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
               channel_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               removed_seq BIGINT NOT NULL,
               removed_at DATETIME(6) NOT NULL,
               UNIQUE (removed_seq)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            // Schema 5: one row per person per reported message, each with
            // its own copy of the message as the server (or, once the purge
            // took it, the reporter's phone) had it. Kept until the
            // moderator clears it: the purge, /me/delete and a removal
            // leave it; deleting the community empties it.
            'reports' => "CREATE TABLE IF NOT EXISTS reports (
               id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
               msg_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               channel_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               channel_name VARCHAR(80) NOT NULL,
               author_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
               author_name VARCHAR(40) NOT NULL,
               reporter_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
               reporter_name VARCHAR(40) NOT NULL,
               kind ENUM('text','image','reply') NOT NULL,
               body TEXT NOT NULL,
               quote_msg_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
               quote_sender VARCHAR(40) NULL,
               quote_snippet VARCHAR(512) NULL,
               quote_is_image TINYINT(1) NULL,
               thumb MEDIUMTEXT NULL,
               image MEDIUMBLOB NULL,
               sent_at DATETIME(6) NOT NULL,
               note VARCHAR(500) NOT NULL DEFAULT '',
               from_reporter_phone TINYINT(1) NOT NULL DEFAULT 0,
               created_at DATETIME(6) NOT NULL,
               UNIQUE (msg_id, reporter_id),
               INDEX (created_at)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    public static function create(Db $db): void
    {
        foreach (self::statements() as $sql) {
            $db->run($sql);
        }
    }

    /** Tests only. Drops in dependency order, then recreates. */
    public static function reset(Db $db): void
    {
        foreach (self::TABLES as $t) {
            $db->run("DROP TABLE IF EXISTS $t");
        }
        self::create($db);
    }

    /** What each table must have, for Installer's check below. */
    public const COLUMNS = [
        'settings' => ['k', 'value'],
        'users' => ['id', 'username', 'pin_hash', 'secret_kind', 'role', 'must_choose_pin',
            'failed_joins', 'join_locked_until', 'acct_failures', 'acct_window_start', 'acct_locked_until', 'acct_locks',
            'acct_failed_at', 'failed_total', 'signins', 'signins_window_start', 'removed_name', 'removed_at', 'removed_seq',
            'previous_name', 'name_changed_at', 'created_at'],
        'pin_ladders' => ['user_id', 'addr', 'failures', 'locked_until', 'locks', 'failed_at', 'ok_at'],
        'wrong_pins' => ['user_id', 'n', 'addr', 'token_hash', 'at'],
        'attempts' => ['k', 'count', 'window_start', 'locked_until'],
        'sessions' => ['token_hash', 'user_id', 'created_at', 'last_seen_at'],
        'channels' => ['id', 'name', 'passcode_hash', 'color', 'created_at'],
        'memberships' => ['channel_id', 'user_id', 'state', 'approved_at', 'updated_at'],
        'messages' => ['id', 'seq', 'channel_id', 'user_id', 'kind', 'body', 'quote_msg_id', 'quote_sender',
            'quote_snippet', 'quote_is_image', 'thumb', 'sent_at', 'received_at'],
        'message_images' => ['msg_id', 'data'],
        'purged_messages' => ['id', 'channel_id', 'purged_at'],
        'reactions' => ['msg_id', 'user_id', 'seq', 'slug', 'updated_at'],
        'removed_messages' => ['id', 'channel_id', 'removed_seq', 'removed_at'],
        'reports' => ['id', 'msg_id', 'channel_id', 'channel_name', 'author_id', 'author_name', 'reporter_id',
            'reporter_name', 'kind', 'body', 'quote_msg_id', 'quote_sender', 'quote_snippet', 'quote_is_image',
            'thumb', 'image', 'sent_at', 'note', 'from_reporter_phone', 'created_at'],
    ];

    /**
     * IF NOT EXISTS adopts any same-named table. Measured without this
     * check: another app's `sessions` table let the install report success
     * and then every sign-in was a 500 (unknown column `token_hash`). A
     * MyISAM `settings` installs and appears to work, but MyISAM has no
     * row locks held to commit, so nextSeq() no longer orders writers and
     * A2's cursor guarantee is gone. Refuse anything that is not this
     * schema's table, by column names and engine.
     */
    public static function verify(Db $db): void
    {
        foreach (self::COLUMNS as $name => $cols) {
            // A name passed as a value, so Db's rewrite cannot prefix it.
            $table = $db->table($name);
            $have = array_map('strtolower', array_column($db->all(
                'SELECT column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?',
                [$table]), 'c'));
            $engine = $db->one('SELECT engine AS e FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$table])['e'] ?? '';
            if (array_diff($cols, $have) !== [] || strcasecmp((string) $engine, 'InnoDB') !== 0) {
                throw new \RuntimeException("this database already has a table named $table that SaneChat did not create; use an empty database");
            }
        }
    }

    public static function isInstalled(Db $db): bool
    {
        try {
            return $db->setting('community_id') !== null;
        } catch (\PDOException) {
            return false; // no settings table yet
        }
    }
}
