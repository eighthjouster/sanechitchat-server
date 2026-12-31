<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
// No page says which PHP runs it (expose_php cannot be set in .user.ini).
header_remove('X-Powered-By');
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$address = $scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
// A missing config.php is a fatal on require, not an exception, so test first.
$config = null;
if (is_file(Sane\configPath())) {
    try {
        $config = require Sane\configPath();
    } catch (\Throwable) {
        $config = null;
    }
}
Sane\Front::page(is_array($config) ? $config : null, $address);
