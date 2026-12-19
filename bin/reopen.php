<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
// php bin/reopen.php --yes: after the moderator deleted the community (every
// route answers 410 community_deleted), drops SaneChat's tables and removes
// config.php, so setup.php shows its form again for a new community. Refuses
// on a community that was not deleted. Command line only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../src/bootstrap.php';
if (($argv[1] ?? '') !== '--yes') {
    fwrite(STDERR, "usage: php bin/reopen.php --yes  (drops the deleted community's tables and config.php)\n");
    exit(64);
}
$path = Sane\configPath();
$config = require $path;
$db = new Sane\Db($config['dsn'], $config['user'], $config['password']);
if ($db->setting('community_deleted_at') === null) {
    fwrite(STDERR, "this community was not deleted; nothing done\n");
    exit(65);
}
// Every table is empty but settings; dropping them leaves an empty database,
// which is what setup asks for.
foreach (Sane\Schema::TABLES as $t) {
    $db->run("DROP TABLE IF EXISTS $t");
}
if (!unlink($path)) {
    fwrite(STDERR, "tables dropped, but $path could not be removed; remove it by hand\n");
    exit(73);
}
echo "reopened: open setup.php to set up a new community\n";
