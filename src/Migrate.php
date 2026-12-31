<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

/**
 * The migrations there are: schema 4 to 5, which only adds tables
 * (removed_messages and reports), 5 to 6, which only adds a column
 * (channels.color, every channel starting at the app's green), 6 to 7,
 * which only adds two (users.previous_name and users.name_changed_at, both
 * empty: nobody has changed their name yet), and 7 to 8, which only adds
 * one (users.secret_kind, 'pin' for everyone: nobody has a password yet).
 * So the live community keeps its accounts and messages. Run by
 * bin/migrate.php, which scripts/deploy-server.sh calls from a copy of the
 * new code, before uploading it to a host still at 4, 5, 6 or 7.
 */
final class Migrate
{
    /** The tables schema 5 added; nothing else changed. */
    public const ADDED_IN_5 = ['removed_messages', 'reports'];

    /**
     * Brings a schema 4, 5, 6 or 7 database to 8 and says what it did. Does
     * nothing at 8. Refuses any other version, or a database with no
     * community, with a RuntimeException. The tables and the column are made
     * first and the version set last (MariaDB commits each of them on its
     * own), and each is made only if missing, so a run that fails on the way
     * can simply be run again.
     */
    public static function run(Db $db): string
    {
        $version = $db->setting('schema_version');
        if ($version === (string) Schema::VERSION) {
            return 'already at schema ' . Schema::VERSION . '; nothing done';
        }
        if (!in_array($version, ['4', '5', '6', '7'], true) || Schema::VERSION !== 8) {
            throw new \RuntimeException('this database is at schema ' . ($version ?? 'none')
                . '; only 4, 5, 6 or 7 can be brought to ' . Schema::VERSION);
        }
        $did = [];
        if ($version === '4') {
            $statements = Schema::statements();
            foreach (self::ADDED_IN_5 as $table) {
                $db->run($statements[$table]);
            }
            $did[] = 'added ' . implode(', ', self::ADDED_IN_5);
        }
        if ($version === '4' || $version === '5') {
            $db->run('ALTER TABLE channels ADD COLUMN IF NOT EXISTS color TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER passcode_hash');
            $did[] = 'added channels.color';
        }
        if ($version !== '7') {
            $db->run('ALTER TABLE users
                ADD COLUMN IF NOT EXISTS previous_name VARCHAR(40) COLLATE utf8mb4_unicode_520_ci NULL AFTER removed_seq,
                ADD COLUMN IF NOT EXISTS name_changed_at DATETIME(6) NULL AFTER previous_name');
            $did[] = 'added users.previous_name and users.name_changed_at';
        }
        $db->run("ALTER TABLE users ADD COLUMN IF NOT EXISTS secret_kind ENUM('pin','password') NOT NULL DEFAULT 'pin' AFTER pin_hash");
        $did[] = 'added users.secret_kind';
        // An existing table of the same name that is not ours stops here,
        // before the version moves.
        Schema::verify($db);
        $db->setSetting('schema_version', (string) Schema::VERSION);
        return "migrated schema $version to " . Schema::VERSION . ': ' . implode('; ', $did);
    }
}
