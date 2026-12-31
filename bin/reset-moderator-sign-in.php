<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
// php bin/reset-moderator-sign-in.php: for a host whose moderator forgot the
// PIN or password. Asks which (PIN or password), then reads the new secret
// twice from a hidden prompt (never from an argument, so it stays out of the
// shell history and the process list). Signs the moderator out everywhere and
// clears every lock. Command line only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';

function ask(string $prompt, bool $hidden = false): string
{
    fwrite(STDERR, $prompt);
    if ($hidden) {
        shell_exec('stty -echo');
    }
    $line = fgets(STDIN);
    if ($hidden) {
        shell_exec('stty echo');
        fwrite(STDERR, "\n");
    }
    return $line === false ? '' : rtrim($line, "\r\n");
}

$config = require Sane\configPath();
$db = Sane\Db::fromConfig($config);
$policy = Sane\Auth::signInPolicy($config);
if ($policy['managed']) {
    fwrite(STDERR, "The moderator's password is managed by the host; change it there.\n");
    exit(65);
}
$kind = strtolower(trim(ask('PIN or password? [pin/password] ')));
if ($kind !== 'pin' && $kind !== 'password') {
    fwrite(STDERR, "Answer pin or password.\n");
    exit(64);
}
if ($kind === 'pin' && $policy['required']) {
    fwrite(STDERR, "This community requires a password for the moderator.\n");
    exit(64);
}
$secret = ask("New $kind: ", true);
if ($secret !== ask("New $kind again: ", true)) {
    fwrite(STDERR, "The two entries differ; nothing changed.\n");
    exit(64);
}
try {
    Sane\Auth::setModeratorSecret($db, $secret, $kind);
} catch (Sane\ApiError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(64);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(65);
}
echo "Moderator sign-in changed. Every phone signed in as the moderator must sign in again.\n";
