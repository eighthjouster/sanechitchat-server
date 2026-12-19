<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

/**
 * Thrown by handlers; App turns it into Response::error. The property is
 * `errorCode`, not `code`: \Exception already owns a non-readonly `$code`,
 * and redeclaring it readonly is a compile-time fatal.
 */
final class ApiError extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
