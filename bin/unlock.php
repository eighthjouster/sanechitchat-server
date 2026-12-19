<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
// php bin/unlock.php <name> [--address <ip>]: clears every lock on that
// person's account (sign-in and PIN-change locks from every address, the
// account-wide lock, the join lock, the correct-sign-in limit). With
// --address, also the per-address sign-in, join, registration and name-check limits of
// that address (a school router that pupils' typos locked). For a host whose
// moderator cannot sign in. Command line only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';
$name = $argv[1] ?? '';
$address = null;
if (($argv[2] ?? null) === '--address') {
    $address = $argv[3] ?? '';
}
if (trim($name) === '' || $address === '' || (isset($argv[2]) && $address === null)) {
    fwrite(STDERR, "usage: php bin/unlock.php <name> [--address <ip>]\n");
    exit(64);
}
$config = require Sane\configPath();
$db = new Sane\Db($config['dsn'], $config['user'], $config['password']);
if (!Sane\Auth::unlock($db, $name)) {
    fwrite(STDERR, "no one is called $name\n");
    exit(65);
}
if ($address !== null) {
    $key = Sane\Throttle::addressKey($address);
    $db->run('DELETE FROM attempts WHERE k IN (?, ?, ?, ?)', ["login:$key", "join:$key", "register:$key", "namecheck:$key"]);
    echo "unlocked $name and address $key\n";
} else {
    echo "unlocked $name\n";
}
