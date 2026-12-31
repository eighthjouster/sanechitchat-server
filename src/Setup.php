<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

/**
 * The one-time web installer behind setup.php. It lives here, not in
 * setup.php, so tests can call it: setup.php loads bootstrap.php, and a test
 * that required it would load it a second time.
 *
 * Until setup is done this page is open to anyone who finds it, so: every
 * value written into the page is escaped, the password and PINs are never
 * written back into the form, and no database or exception detail reaches the
 * page, only the sentences below.
 */
final class Setup
{
    public const CANNOT_CONNECT = 'SaneChitChat could not connect to that database. Check the host, user and password.';
    public const BAD_HOST = 'That database host is not a host name or address. Use the one your host gave you, often 127.0.0.1 or localhost.';
    public const BAD_DATABASE = 'Use a database name of up to 64 letters, digits, underscores (_), dollar signs or hyphens, with no spaces.';
    public const CANNOT_CREATE = 'SaneChitChat could not open that database. It does not exist or this database user has no rights on it, and the user may not create it. In your hosting panel, create an empty database, give this user all privileges on it, then try again.';
    public const CANNOT_SAVE = 'SaneChitChat cannot save its settings in this folder. Ask your host to let PHP write to it, then try again.';
    public const SAVE_FAILED = 'SaneChitChat set up the database but could not save its settings file. Ask your host to check the folder, then empty the database and try again.';
    public const ALREADY_HOLDS = 'That database already holds a SaneChitChat community. Use an empty database, or restore its settings file.';
    public const FOREIGN_TABLES = 'That database already has tables SaneChitChat did not create. Use an empty database.';
    public const INSTALL_FAILED = 'SaneChitChat could not set up that database. Check that the user may create tables, then try again.';
    public const BAD_PORT = 'Use a port number from 1 to 65535, or leave the port empty.';
    public const BAD_COMMUNITY = 'Choose a community name of up to 60 characters.';
    public const BAD_MODERATOR = 'Choose a moderator name of 1 to 40 characters.';
    public const BAD_PREFIX = 'Use up to 20 letters, digits or underscores for the table prefix.';
    public const BAD_PIN = 'Use 4 digits for the PIN.';
    public const PIN_MISMATCH = 'The two PINs are different. Type the same PIN twice.';
    public const PASSWORD_MISMATCH = 'The two passwords are different. Type the same password twice.';
    public const UNREACHABLE = 'SaneChitChat is set up but could not reach its database';

    /**
     * Decided on config.php alone. Once it exists the form is never shown,
     * even while the database is down: a form then would let a stranger
     * re-point an installed community at a database they control. A
     * community its moderator deleted stays closed the same way: the host
     * reopens it by hand (docs/server.md, bin/reopen.php).
     */
    public static function decide(bool $configExists, ?Db $db): string
    {
        if (!$configExists) {
            return 'form';
        }
        if ($db === null || !Schema::isInstalled($db)) {
            return 'unreachable';
        }
        return $db->setting('community_deleted_at') !== null ? 'deleted' : 'installed';
    }

    /**
     * Anything at the path counts as set up: a file, a directory, or a
     * symlink even when it points nowhere (is_file follows the link and
     * would say no, putting the form back up).
     */
    public static function configExists(string $path): bool
    {
        return file_exists($path) || is_link($path);
    }

    /** Connects for setup. A host that never answers gives up after 5 s instead of holding a PHP worker for a minute. */
    public static function connect(string $dsn, string $user, string $password, string $prefix = ''): Db
    {
        return new Db($dsn, $user, $password, [\PDO::ATTR_TIMEOUT => 5], $prefix);
    }

    /**
     * True for a POST another site's page made the browser send. Browsers
     * send Sec-Fetch-Site (and Origin) on form posts; a request without
     * either is not a browser acting for someone else, so it is let through.
     */
    public static function isCrossSite(array $server): bool
    {
        $site = $server['HTTP_SEC_FETCH_SITE'] ?? '';
        if (is_string($site) && $site !== '') {
            return !in_array(strtolower($site), ['same-origin', 'none'], true);
        }
        $origin = $server['HTTP_ORIGIN'] ?? '';
        if (!is_string($origin) || $origin === '') {
            return false;
        }
        $parts = parse_url($origin);
        if ($parts === false || !isset($parts['host'])) {
            return true; // includes "null", sent by sandboxed and privacy-sensitive contexts
        }
        $hostPort = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $hostPort !== strtolower((string) ($server['HTTP_HOST'] ?? ''));
    }

    /** What GET shows. */
    public static function page(string $state, string $address): Response
    {
        return match ($state) {
            'form' => self::form([], null, 200),
            'installed' => self::alreadySetUp($address, 200),
            'deleted' => self::deleted(200),
            default => self::html(503, self::UNREACHABLE,
                '<h1>' . self::e(self::UNREACHABLE) . '</h1><p>Ask your host to check that the database is running, then open this page again.</p>'),
        };
    }

    public static function crossSite(): Response
    {
        return self::html(403, 'Open this page again',
            '<h1>Open this page again</h1><p>This form only works from its own page. Open setup.php in your browser and fill it in there.</p>');
    }

    public static function handlePost(array $form, bool $configExists, ?Db $db, string $address = ''): Response
    {
        // The hijack this guards against is a POST, so POST asks first too.
        $state = self::decide($configExists, $db);
        if ($state === 'deleted') {
            return self::deleted(403);
        }
        if ($state !== 'form') {
            return self::alreadySetUp($address, 403);
        }
        $f = [];
        foreach (['host', 'port', 'database', 'user', 'password', 'community', 'moderator', 'pin', 'pin2', 'prefix',
            'kind', 'modpassword', 'modpassword2'] as $k) {
            $f[$k] = is_string($form[$k] ?? null) ? $form[$k] : '';
        }
        $f['host'] = trim($f['host']);
        $f['port'] = trim($f['port']);
        $f['database'] = trim($f['database']);
        $f['user'] = trim($f['user']);
        $f['prefix'] = trim($f['prefix']);
        // Trimmed as sign-in trims what it is sent (Request::str), or a
        // PIN posted with a line break could never be typed (second sweep L10).
        $f['pin'] = trim($f['pin'], " \t\n\r");
        $f['pin2'] = trim($f['pin2'], " \t\n\r");
        // A moderator password is taken exactly as typed, nothing trimmed.
        $f['kind'] = $f['kind'] === 'password' ? 'password' : 'pin';
        $secret = $f['kind'] === 'password' ? $f['modpassword'] : $f['pin'];

        // Host and name go into the DSN, where a ";" would add parameters of
        // the visitor's choosing, so they are held to plain names, or an IPv6
        // address (with or without its brackets) that PHP itself validates.
        $ipv6 = preg_match('/^\[?([0-9A-Fa-f:.]{2,45})\]?$/', $f['host'], $m) === 1
            && ($f['host'][0] === '[') === str_ends_with($f['host'], ']')
            && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (!($ipv6 || preg_match('/^[A-Za-z0-9._-]{1,253}$/', $f['host']))) {
            return self::form($f, self::BAD_HOST, 400);
        }
        if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $f['database'])) {
            return self::form($f, self::BAD_DATABASE, 400);
        }
        if ($f['user'] === '') {
            return self::form($f, self::CANNOT_CONNECT, 400);
        }
        // The same rules, in the same order, as Installer::install and
        // bin/install.php: an empty community name becomes SaneChat.
        $community = trim($f['community'], " \t\n\r");
        try {
            Installer::validateCommunityName($community === '' ? 'SaneChitChat' : $community);
        } catch (ApiError) {
            return self::form($f, self::BAD_COMMUNITY, 400);
        }
        try {
            Auth::validateUsername($f['moderator']);
        } catch (ApiError) {
            return self::form($f, self::BAD_MODERATOR, 400);
        }
        if ($f['kind'] === 'password') {
            try {
                Auth::validatePassword($f['modpassword']);
            } catch (ApiError $e) {
                // What is wrong with it: too short, too long, a line break.
                return self::form($f, $e->getMessage(), 400);
            }
            if (!hash_equals($f['modpassword'], $f['modpassword2'])) {
                return self::form($f, self::PASSWORD_MISMATCH, 400);
            }
        } else {
            try {
                Installer::validateModeratorPin($f['pin']);
            } catch (ApiError) {
                return self::form($f, self::BAD_PIN, 400);
            }
            if (!hash_equals($f['pin'], $f['pin2'])) {
                return self::form($f, self::PIN_MISMATCH, 400);
            }
        }
        try {
            Installer::validateTablePrefix($f['prefix']);
        } catch (ApiError) {
            return self::form($f, self::BAD_PREFIX, 400);
        }
        // Optional: a host whose MariaDB is not on 3306 (audit L11).
        $port = null;
        if ($f['port'] !== '') {
            if (!preg_match('/^[0-9]{1,5}$/', $f['port']) || (int) $f['port'] < 1 || (int) $f['port'] > 65535) {
                return self::form($f, self::BAD_PORT, 400);
            }
            $port = (int) $f['port'];
        }

        $dsn = Installer::dsn($f['host'], $port, $f['database']);
        try {
            $target = self::connect($dsn, $f['user'], $f['password'], $f['prefix']);
        } catch (\Throwable $e) {
            self::log($e);
            if (!self::isUnknownDatabase($e)) {
                return self::form($f, self::CANNOT_CONNECT, 400);
            }
            // The server answered and knows the user, but would not open a
            // database of that name: make it, where the user may (their own server, a
            // VPS). On shared hosting the user usually may not, and the
            // answer says where databases are made there. The name is held
            // to [A-Za-z0-9_$-] above, so it cannot leave its backticks.
            try {
                $server = self::connect(Installer::dsn($f['host'], $port, null), $f['user'], $f['password']);
                $server->pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $f['database'] . '` CHARACTER SET utf8mb4');
                $server = null;
                $target = self::connect($dsn, $f['user'], $f['password'], $f['prefix']);
            } catch (\Throwable $e) {
                self::log($e);
                return self::form($f, self::CANNOT_CREATE, 400);
            }
        }

        // Refuse before installing: a database installed without a settings
        // file would answer every retry with "already holds a community".
        $path = configPath();
        if (!is_writable(dirname($path)) || self::configExists($path)) {
            return self::form($f, self::CANNOT_SAVE, 400);
        }

        try {
            Installer::install($target, $community, $f['moderator'], $secret, null, $f['kind']);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'already installed') {
                return self::form($f, self::ALREADY_HOLDS, 409);
            }
            if (str_starts_with($e->getMessage(), 'this database already has a table named')) {
                return self::form($f, self::FOREIGN_TABLES, 409);
            }
            self::log($e);
            return self::form($f, self::INSTALL_FAILED, 500);
        }

        try {
            Installer::writeConfig($path, $dsn, $f['user'], $f['password'], [], $f['prefix']);
        } catch (\RuntimeException $e) {
            self::log($e);
            return self::form($f, self::SAVE_FAILED, 500);
        }

        return self::html(200, 'Your community is ready',
            '<h1>Your community is ready</h1>'
            . '<p>Open SaneChitChat and enter this address on the Community address screen. On a phone already in a community, go to Settings, then Change community. Sign in as '
            . self::e(trim($f['moderator'], " \t\n\r")) . ' with the ' . ($f['kind'] === 'password' ? 'password' : 'PIN')
            . ' you chose.</p>'
            . self::addressBlock($address));
    }

    /**
     * An example database name for the form's hint, from this folder's name
     * (the community's address): "sanechitchat_ourclub" for /ourclub. Only
     * shown as a hint, never filled in: on shared hosting the panel decides
     * the real name, prefix and all.
     */
    private static function exampleDatabaseName(): string
    {
        $folder = strtolower(basename(dirname(configPath())));
        $folder = trim((string) preg_replace('/[^a-z0-9]+/', '_', $folder), '_');
        return $folder === '' ? 'sanechitchat' : substr('sanechitchat_' . $folder, 0, 40);
    }

    /**
     * A failed connection whose user and password were accepted but whose
     * database was not: error 1049 ("Unknown database"), or 1044 ("Access
     * denied ... to database"), which is what a user with no rights gets for
     * a database that does not exist (measured on MariaDB 10.11: the server
     * does not say which). A wrong password is 1045 and is not this.
     */
    private static function isUnknownDatabase(\Throwable $e): bool
    {
        if (!$e instanceof \PDOException) {
            return false;
        }
        foreach ([1049, 1044] as $code) {
            if ((int) $e->getCode() === $code || (int) ($e->errorInfo[1] ?? 0) === $code
                || str_contains($e->getMessage(), "[$code]")) {
                return true;
            }
        }
        return false;
    }

    /** The address as text and, under it, as a code the app's "Scan a code" reads. */
    private static function addressBlock(string $address): string
    {
        $qr = '';
        if ($address !== '') {
            try {
                $qr = '<p>Or scan this code with Scan a code on that screen:</p><div class="qr">' . Qr::svg($address) . '</div>';
            } catch (\Throwable) {
                // Too long for a code: the text is enough.
            }
        }
        return '<code>' . self::e($address) . '</code>' . $qr;
    }

    private static function alreadySetUp(string $address, int $status): Response
    {
        return self::html($status, 'Already set up',
            '<h1>Already set up</h1><p>This SaneChitChat community is ready. Open SaneChitChat and enter this address on the Community address screen. On a phone already in a community, go to Settings, then Change community.</p>'
            . self::addressBlock($address));
    }

    private static function deleted(int $status): Response
    {
        return self::html($status, 'Community deleted',
            '<h1>Community deleted</h1><p>The moderator deleted this SaneChitChat community. Nothing of it is left. '
            . 'To start a new community here, ask your host to empty the database and remove the settings file, then open this page again.</p>');
    }

    /** The form, filled back in with what was sent, except the passwords and PINs. */
    private static function form(array $f, ?string $error, int $status): Response
    {
        $isPassword = ($f['kind'] ?? '') === 'password';
        $pinChecked = $isPassword ? '' : ' checked';
        $passwordChecked = $isPassword ? ' checked' : '';
        $v = static fn(string $k, string $default = ''): string => self::e(($f[$k] ?? '') !== '' ? $f[$k] : $default);
        $error = $error === null ? '' : '<p class="error" role="alert">' . self::e($error) . '</p>';
        $example = self::e(self::exampleDatabaseName());
        return self::html($status, 'Set up SaneChitChat', <<<HTML
<h1>Set up SaneChitChat</h1>
<p>Fill this in once. You need a database user from your host.</p>
$error
<form method="post" action="setup.php">
<fieldset><legend>Database</legend>
<label>Database host<input name="host" value="{$v('host', '127.0.0.1')}" required autocomplete="off"></label>
<label>Database port, if your host gave you one<input name="port" value="{$v('port')}" inputmode="numeric" maxlength="5" autocomplete="off"></label>
<label>Database name<input name="database" value="{$v('database')}" required autocomplete="off" aria-describedby="database-hint"></label>
<p class="hint" id="database-hint">For example <code>{$example}</code>. If it does not exist yet, setup creates it where your database user may. On most shared hosting, create it in your hosting panel first and use the name the panel shows, which usually starts with your account name.</p>
<label>Database user<input name="user" value="{$v('user')}" required autocomplete="off"></label>
<label>Database password<input name="password" type="password" autocomplete="new-password"></label>
<label>Table prefix (optional)<input name="prefix" value="{$v('prefix')}" maxlength="20" autocomplete="off" aria-describedby="prefix-hint"></label>
<p class="hint" id="prefix-hint">Leave empty unless this database is shared with another application.</p>
</fieldset>
<fieldset><legend>Community</legend>
<label>Community name<input name="community" value="{$v('community')}" maxlength="60" placeholder="SaneChitChat"></label>
<label>Moderator name<input name="moderator" value="{$v('moderator')}" maxlength="40" required autocomplete="off"></label>
<fieldset><legend>Moderator signs in with</legend>
<label><input name="kind" value="pin" type="radio"$pinChecked> PIN (4 digits)</label>
<label><input name="kind" value="password" type="radio"$passwordChecked> Password (at least 8 characters)</label>
</fieldset>
<p class="hint">Fill in the PIN or the password, whichever you chose.</p>
<label>PIN<input name="pin" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="new-password"></label>
<label>PIN again<input name="pin2" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="new-password"></label>
<label>Password<input name="modpassword" type="password" autocomplete="new-password"></label>
<label>Password again<input name="modpassword2" type="password" autocomplete="new-password"></label>
</fieldset>
<button type="submit">Set up</button>
</form>
HTML);
    }

    private static function html(int $status, string $title, string $inner): Response
    {
        $title = self::e($title);
        $body = <<<HTML
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>$title</title>
<style>body{font-family:system-ui,sans-serif;max-width:32rem;margin:3rem auto;padding:0 1rem;color:#2b2a26;background:#f7f4ee}
code{display:block;padding:.75rem;background:#fff;border:1px solid #d9d4c7;border-radius:.5rem;word-break:break-all}
button{margin-top:.75rem;padding:.6rem 1rem;border:0;border-radius:.5rem;background:#4b6b4f;color:#fff;font-size:1rem}
fieldset{border:1px solid #d9d4c7;border-radius:.5rem;margin:0 0 1rem;padding:.75rem}
label{display:block;margin:.5rem 0}
input{display:block;box-sizing:border-box;width:100%;margin-top:.25rem;padding:.5rem;border:1px solid #d9d4c7;border-radius:.5rem;font-size:1rem;background:#fff;color:inherit}
input[type=radio]{display:inline;width:auto;margin:0 .4rem 0 0}
.qr{width:14rem;max-width:100%;margin:0 auto 1rem}.qr svg{display:block;width:100%;height:auto;border-radius:.5rem}
.hint{margin:-.25rem 0 .5rem;font-size:.9rem;color:#5b6157}.hint code{display:inline;padding:0 .2rem;border:0;background:none;white-space:nowrap}
.error{padding:.75rem;border:1px solid #b5533c;border-radius:.5rem;background:#fff;color:#8a3a26}</style></head>
<body>
$inner
</body></html>

HTML;
        return new Response($status, $body, 'text/html; charset=utf-8', [
            'Cache-Control' => 'no-store',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        ]);
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Class and message only: a trace's arguments would include the password and PIN. */
    private static function log(\Throwable $e): void
    {
        error_log('sanechat setup: ' . get_class($e) . ': ' . $e->getMessage());
    }
}
