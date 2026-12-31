<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\Auth;
use Sane\Db;
use Sane\Request;
use Sane\Response;

final class Info
{
    public static function get(Db $db, Request $req, array $options): Response
    {
        $mod = $db->one("SELECT username, secret_kind FROM users WHERE role = 'moderator' ORDER BY created_at LIMIT 1");
        $policy = Auth::signInPolicy($options);
        return Response::json([
            'communityId' => $db->setting('community_id'),
            'communityName' => $db->setting('community_name'),
            'moderatorName' => $mod['username'] ?? '',
            'apiVersion' => 1,
            // How the moderator signs in, so the app shows the right field:
            // a password whenever the host checks it.
            'moderatorSignIn' => $policy['managed'] || ($mod['secret_kind'] ?? 'pin') === 'password' ? 'password' : 'pin',
            'moderatorPasswordRequired' => $policy['required'],
            'moderatorPasswordManaged' => $policy['managed'],
            'moderatorHandover' => $policy['handover'],
        ]);
    }
}
