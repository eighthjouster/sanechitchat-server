<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';
$config = require Sane\configPath();
$db = Sane\Db::fromConfig($config);
echo Sane\Purge::run($db), " messages removed\n";
