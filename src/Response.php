<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

final class Response
{
    public function __construct(
        public readonly int $status,
        public readonly array|string $body,
        public readonly string $contentType = 'application/json; charset=utf-8',
        public array $headers = [],
    ) {}

    public static function json(array $body, int $status = 200): self
    {
        return new self($status, $body);
    }

    public static function error(string $code, string $message, int $status): self
    {
        return new self($status, ['error' => $code, 'message' => $message]);
    }

    /**
     * The one way an answer becomes JSON. Unescaped Unicode and slashes: as
     * \uXXXX an emoji took 12 bytes instead of 4, and a page of emoji chat
     * twice the size (second sweep M2). JSON_INVALID_UTF8_SUBSTITUTE: a path
     * with bad UTF-8 must still get a body, not json_encode's false.
     */
    public static function encode(array $body): string
    {
        return (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function bytes(string $data, string $contentType): self
    {
        return new self(200, $data, $contentType);
    }
}
