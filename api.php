<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
// No page says which PHP runs it (expose_php cannot be set in .user.ini).
header_remove('X-Powered-By');

// A missing or unreadable config.php is "not installed" (null), not a crash.
// A config.php that is there but broken is a database-side failure
// (server_error), not "not installed": [] makes Front::api answer that.
$config = null;
if (is_file(Sane\configPath())) {
    try {
        $config = require Sane\configPath();
    } catch (\Throwable $e) {
        $config = [];
    }
    if (!is_array($config)) {
        $config = [];
    }
}
Sane\Front::api($config);
