<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
// php bin/migrate.php: brings the database named in config.php (or
// SANECHAT_CONFIG) from schema 4, 5, 6 or 7 to the schema of this code (8),
// by adding the tables 5 added, the column 6 added (channels.color), the two
// 7 added (users.previous_name, users.name_changed_at) and the one 8 added
// (users.secret_kind). Does nothing at 8;
// refuses any other version (exit 65).
// Back the database up first. Command line only; scripts/deploy-server.sh
// runs it from a copy of the new code before uploading, with SANECHAT_CONFIG
// naming the live config.php.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';
$config = require Sane\configPath();
$db = Sane\Db::fromConfig($config);
try {
    echo Sane\Migrate::run($db), "\n";
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(65);
}
