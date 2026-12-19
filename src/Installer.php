<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Installer
{
    public static function validateCommunityName(string $name): void
    {
        if (!Text::isPrintableName($name, 60)) {
            throw new ApiError('bad_name', 'community name must be 1 to 60 printable characters', 400);
        }
    }

    /**
     * The moderator's PIN is exactly four digits, stricter than the API's 4
     * to 8, because the app's PIN pad takes four: a longer PIN chosen here
     * could never be typed in to sign in. Used by setup.php and install.php.
     */
    public static function validateModeratorPin(string $pin): void
    {
        if (!preg_match('/^[0-9]{4}\z/', $pin)) { // \z: $ also matches before a final line break
            throw new ApiError('bad_pin_shape', 'Use 4 digits for the PIN.', 400);
        }
    }

    /** An origin as a browser sends it: scheme, host, optional port, nothing after. */
    public static function isOrigin(string $origin): bool
    {
        return preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?\z#', $origin) === 1
            || preg_match('#^https?://\[[0-9A-Fa-f:.]+\](:[0-9]{1,5})?\z#', $origin) === 1;
    }

    /**
     * The PDO DSN for a database. An IPv6 literal goes in brackets, which is
     * the only form PDO's MySQL driver accepts (measured: host=::1 fails to
     * resolve, host=[::1] connects). A null port leaves the driver's default.
     */
    public static function dsn(string $host, ?int $port, ?string $database): string
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = "[$host]";
        }
        // No database: a connection to the server alone, which setup uses to
        // create a database that does not exist yet.
        return "mysql:host=$host;" . ($port === null ? '' : "port=$port;")
            . ($database === null ? '' : "dbname=$database;") . 'charset=utf8mb4';
    }

    /** Creates the schema, settings and the moderator. Returns the community id. */
    public static function install(Db $db, string $communityName, string $moderator,
        string $pin, ?int $pinCost = null): string
    {
        if (Schema::isInstalled($db)) {
            throw new \RuntimeException('already installed');
        }
        // The same 1-to-60-printable rule as the moderator settings screen,
        // in one place. Only the installer falls back to SaneChat
        // when the name is empty; the settings screen refuses an empty name.
        $trimmed = trim($communityName, " \t\n\r");
        $communityName = $trimmed === '' ? 'SaneChitChat' : $trimmed; // not ?:, which would turn "0" into SaneChitChat
        self::validateCommunityName($communityName);
        Auth::validateUsername($moderator);
        self::validateModeratorPin($pin);
        // Every statement is CREATE TABLE IF NOT EXISTS, so this finishes a
        // schema an interrupted first install left half made (measured: with
        // a plain CREATE TABLE gated on `settings` existing, a database holding
        // only `settings` failed every later attempt), and parallel installers
        // do not trip over each other. The INSERT below decides who installs.
        Schema::create($db);
        Schema::verify($db);
        $id = uuid();
        try {
            return $db->transaction(function (Db $db) use ($id, $communityName, $moderator, $pin, $pinCost) {
            // First statement and the real refusal: a plain INSERT of the
            // community id, which only one installer can win. The
            // isInstalled() check above is only the fast path (measured: five
            // parallel installers all "succeeded" without this, leaving five
            // moderators).
            $db->run("INSERT INTO settings (k, value) VALUES ('community_id', ?)", [$id]);
            $db->setSetting('schema_version', (string) Schema::VERSION);
            $db->setSetting('community_name', $communityName);
            $db->setSetting('seq', '0');
            $db->setSetting('last_purge_at', Clock::now());
            $db->setSetting('poll_active_chat_seconds', '4');
            $db->setSetting('poll_channel_list_seconds', '15');
            $db->run("INSERT INTO users (id, username, pin_hash, role, created_at) VALUES (?, ?, ?, 'moderator', ?)",
                [uuid(), trim($moderator), Auth::hashPin($pin, $pinCost), Clock::now()]);
            return $id;
            });
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new \RuntimeException('already installed');
            }
            throw $e;
        }
    }

    /**
     * Writes config.php. fopen 'x' creates the file or fails if anything is
     * already at the path (a file, or a symlink, dangling or not), so the
     * second of two racing installers cannot replace the first one's
     * settings. The values go through var_export, never into PHP source by
     * concatenation.
     */
    public static function writeConfig(string $path, string $dsn, string $user, string $password,
        array $corsOrigins = []): void
    {
        $php = "<?php\nreturn " . var_export([
            'dsn' => $dsn, 'user' => $user, 'password' => $password, 'pin_cost' => 10,
            // Web pages allowed to call the API from a browser (CORS), as
            // exact origins such as 'http://localhost:8099'. The apps need none.
            'cors_origins' => array_values($corsOrigins),
        ], true) . ";\n";
        // It holds the database password, so it is created private (umask)
        // and set to its final mode before a byte is written: readable by
        // the owner and group (the PHP user on shared hosting), never by
        // others, never writable by anyone else.
        $oldUmask = umask(0027);
        try {
            $fh = @fopen($path, 'x');
        } finally {
            umask($oldUmask);
        }
        if ($fh === false) {
            throw new \RuntimeException('could not create the settings file');
        }
        @chmod($path, 0640);
        $written = @fwrite($fh, $php);
        $closed = @fclose($fh);
        if ($written !== strlen($php) || !$closed) {
            // We created it, so removing a half-written file is ours to do;
            // left behind it would read as "set up" with nothing that works.
            @unlink($path);
            throw new \RuntimeException('could not write the settings file');
        }
    }
}
