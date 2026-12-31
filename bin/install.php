<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';

// Every value-taking option is declared with one colon (required value):
// getopt's "optional value" form (::) only binds a value written as
// --opt=value and silently turns `--name "Dev community"` into false.
$opts = getopt('', ['db:', 'host:', 'port:', 'user:', 'password:', 'moderator:', 'pin:', 'moderator-password:', 'name:', 'create-db', 'config:', 'cors-origins:', 'prefix:']);
// The moderator signs in with a PIN (--pin) or a password
// (--moderator-password, kept exactly as given): one of the two.
$hasPin = is_string($opts['pin'] ?? null);
$hasModPassword = is_string($opts['moderator-password'] ?? null);
foreach (['db', 'moderator'] as $required) {
    if (!isset($opts[$required]) || !is_string($opts[$required]) || $hasPin === $hasModPassword) {
        fwrite(STDERR, "usage: install.php --db NAME --moderator NAME (--pin DIGITS | --moderator-password TEXT) [--name \"Community\"] [--host 127.0.0.1] [--port 3306] [--user root] [--password root] [--create-db] [--prefix p_] [--config path] [--cors-origins http://localhost:8099,...]\n");
        exit(64);
    }
}
$str = static fn(string $k, string $default): string => is_string($opts[$k] ?? null) ? $opts[$k] : $default;
$host = $str('host', '127.0.0.1');
$user = $str('user', 'root');
$password = $str('password', 'root');
$dbName = $opts['db'];
$configPath = $str('config', Sane\configPath());
// Web pages allowed to call the API from a browser (config's cors_origins):
// only the local web build needs any. Comma-separated exact origins.
$corsOrigins = [];
if (isset($opts['cors-origins'])) {
    $corsOrigins = is_string($opts['cors-origins'])
        ? array_values(array_filter(array_map('trim', explode(',', $opts['cors-origins'])), 'strlen')) : [];
    foreach ($corsOrigins === [] ? [''] : $corsOrigins as $origin) {
        if (!Sane\Installer::isOrigin($origin)) {
            fwrite(STDERR, "--cors-origins takes origins such as http://localhost:8099, comma-separated\n");
            exit(64);
        }
    }
}
// Refuse before touching the database: installing and then failing to write
// the config would leave a community nobody can reach, and a rerun would say
// "already installed".
if (is_file($configPath)) {
    fwrite(STDERR, "$configPath already exists; move it aside to install another community\n");
    exit(65);
}

$prefix = $str('prefix', '');
try {
    Sane\Installer::validateTablePrefix($prefix);
} catch (Sane\ApiError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(65);
}

$port = null;
if (isset($opts['port'])) {
    if (!is_string($opts['port']) || !ctype_digit($opts['port']) || (int) $opts['port'] < 1 || (int) $opts['port'] > 65535) {
        fwrite(STDERR, "--port must be a number from 1 to 65535\n");
        exit(64);
    }
    $port = (int) $opts['port'];
}
$dsn = Sane\Installer::dsn($host, $port, $dbName);
try {
    // Connecting is inside the try too: a PDOException is a RuntimeException,
    // and uncaught its stack trace prints the database password (measured).
    if (isset($opts['create-db'])) {
        $root = new PDO(preg_replace('/dbname=[^;]*;/', '', $dsn), $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $root->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $db = new Sane\Db($dsn, $user, $password, [], $prefix);
    $id = Sane\Installer::install($db, $str('name', 'SaneChat'), $opts['moderator'],
        $hasPin ? $opts['pin'] : $opts['moderator-password'], null, $hasPin ? 'pin' : 'password');
} catch (Sane\ApiError|RuntimeException $e) {
    // One readable line and a usage-style exit code. Uncaught, PHP prints a
    // stack trace whose arguments include the moderator's PIN or password.
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(65);
}
try {
    Sane\Installer::writeConfig($configPath, $dsn, $user, $password, $corsOrigins, $prefix);
} catch (RuntimeException $e) {
    fwrite(STDERR, "installed community $id but could not write $configPath; empty the database and try again\n");
    exit(73);
}
echo "installed community $id; config written to $configPath\n";
