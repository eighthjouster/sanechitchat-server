<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
// Open to anyone until setup is done: no warning, path or database detail may
// reach the page, from bootstrap.php onwards. The work is in src/Setup.php,
// where tests can reach it.
ini_set('display_errors', '0');
// No page says which PHP runs it (expose_php cannot be set in .user.ini).
header_remove('X-Powered-By');
require __DIR__ . '/src/bootstrap.php';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$address = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');

try {
    // Decided on config.php alone, then the database only to tell
    // "installed" from "unreachable".
    $configExists = Sane\Setup::configExists(Sane\configPath());
    $db = null;
    // Only a regular file is required: require on a dangling link or a
    // directory is a fatal error, not an exception. Anything else there is
    // "set up but unreachable", never the form.
    if (is_file(Sane\configPath())) {
        try {
            $config = require Sane\configPath();
            $db = new Sane\Db($config['dsn'], $config['user'], $config['password']);
        } catch (\Throwable $e) {
            error_log('sanechat setup: ' . get_class($e) . ': ' . $e->getMessage());
        }
    }
    $state = Sane\Setup::decide($configExists, $db);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        // A stranger's page could make a visitor's browser post here; only
        // this page's own form is accepted.
        $res = $state === 'form' && Sane\Setup::isCrossSite($_SERVER)
            ? Sane\Setup::crossSite()
            : Sane\Setup::handlePost($_POST, $configExists, $db, $address);
    } else {
        $res = Sane\Setup::page($state, $address);
    }
} catch (\Throwable $e) {
    error_log('sanechat setup: ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Something went wrong. Open this page again in a few minutes.\n";
    exit;
}

http_response_code($res->status);
foreach ($res->headers as $k => $v) {
    header("$k: $v");
}
header('Content-Type: ' . $res->contentType);
echo $res->body;
