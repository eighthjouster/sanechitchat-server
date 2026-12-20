<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
// Hand-rolled PSR-4 autoloader so the server runs with no Composer at all.
declare(strict_types=1);
namespace Sane;

\spl_autoload_register(static function (string $class): void {
    if (!\str_starts_with($class, 'Sane\\')) {
        return;
    }
    $file = __DIR__ . '/' . \str_replace('\\', '/', \substr($class, 5)) . '.php';
    if (\is_file($file)) {
        require $file;
    }
});

/** Where config.php lives. SANECHAT_CONFIG lets a second local instance use its own. */
function configPath(): string
{
    return getenv('SANECHAT_CONFIG') ?: dirname(__DIR__) . '/config.php';
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
