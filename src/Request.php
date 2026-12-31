<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $params,   // route captures, e.g. ['msgId' => ...]
        public readonly array $query,
        public readonly array $json,     // decoded body, [] when empty
        public readonly array $headers,  // lower-cased keys
        public ?array $user = null,      // users row once authenticated
        public readonly string $remoteAddr = '',
    ) {}

    /**
     * What an id looks like: the app and the server only ever make lower-case
     * UUIDs, and tests use short lower-case names. Upper case is refused, so
     * one id can never be spelt two ways (audit L1; the columns compare
     * bytes too, see Schema).
     */
    public const ID = '[a-z0-9-]{1,36}';

    public static function isId(string $s): bool
    {
        return preg_match('/^' . self::ID . '\z/', $s) === 1;
    }

    /**
     * The id in body field [key], or null when it is not one. Every id from
     * a body goes through here, and every id in a path through a route
     * pattern of the same alphabet, before it reaches SQL: the id columns
     * are ascii_bin, and a non-ASCII value compared to one is MariaDB error
     * 1267, a 500 (pass-1 review m10). Read one character over the limit, so
     * an over-long id is refused rather than cut down to one that may exist.
     */
    public function id(string $key): ?string
    {
        $v = $this->str($key, 37);
        return self::isId($v) ? $v : null;
    }

    public function str(string $key, int $max = 10000): string
    {
        $v = $this->json[$key] ?? '';
        // Whitespace only: PHP's default trim() also strips NUL, which would
        // let "name\0" past the control-character checks as "name".
        return is_string($v) ? mb_substr(trim($v, " \t\n\r"), 0, $max) : '';
    }

    /**
     * Body field [key] exactly as sent, nothing trimmed, cut to [max]
     * characters; '' when absent or not a string. For passwords, which are
     * taken exactly as typed: spaces at either end are part of them.
     */
    public function raw(string $key, int $max): string
    {
        $v = $this->json[$key] ?? '';
        return is_string($v) ? mb_substr($v, 0, $max) : '';
    }

    public function bearer(): ?string
    {
        $h = $this->headers['authorization'] ?? '';
        return str_starts_with($h, 'Bearer ') ? substr($h, 7) : null;
    }
}
