<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\Db;
use Sane\Request;
use Sane\Response;

final class Info
{
    public static function get(Db $db, Request $req, array $options): Response
    {
        $mod = $db->one("SELECT username FROM users WHERE role = 'moderator' ORDER BY created_at LIMIT 1");
        return Response::json([
            'communityId' => $db->setting('community_id'),
            'communityName' => $db->setting('community_name'),
            'moderatorName' => $mod['username'] ?? '',
            'apiVersion' => 1,
        ]);
    }
}
