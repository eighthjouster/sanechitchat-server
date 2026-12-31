<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\ApiError;
use Sane\Auth;
use Sane\Clock;
use Sane\Db;
use Sane\Request;
use Sane\Response;
use Sane\Schema;
use Sane\Text;

final class Community
{
    /**
     * The moderator deletes the whole community, for good: every account,
     * channel, message and picture. Only `settings` stays, with
     * community_deleted_at, and from then on App answers every route with
     * 410 community_deleted. Setup stays closed (config.php is still
     * there); docs/server.md says how the host starts again.
     *
     * Asks for the community's name, typed (compared as names are, see
     * Text::foldName), as well as the PIN (or password): this cannot be undone, and a
     * stolen signed-in phone must not do it with a PIN guess alone.
     */
    public static function delete(Db $db, Request $req, array $options): Response
    {
        $me = $req->user;
        $pin = Auth::secretOf($req);
        $typed = trim($req->str('communityName', 200), " \t\n\r");
        $name = $db->setting('community_name') ?? 'SaneChitChat';
        // Before the PIN, so a typo in the name does not cost a guess.
        if ($typed === '' || Text::foldName($typed) !== Text::foldName($name)) {
            throw new ApiError('name_mismatch', 'that is not the community name', 409);
        }
        $auth = new Auth($db, $options);
        if ($auth->isLocked($me['id'], $me['addr_key'])) {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        $result = $auth->attempt($me['id'], 'pin',
            static fn(array $row) => $auth->matches($row, $pin),
            static function (Db $db, array $row): void {
                // Handed over since the request was checked: no longer theirs to delete.
                if ($row['role'] !== 'moderator') {
                    throw new ApiError('not_moderator', 'moderator only', 403);
                }
                // The seq lock, which every post and reaction takes (A2):
                // none of them lands between the deletes below.
                $db->nextSeq();
                // Children before parents. Settings hold nothing about any
                // member (names, PINs and sessions are all in the tables
                // emptied here) but the wipe markers below, so they stay,
                // and with them the counter and the schema version the
                // guard in App reads.
                foreach (Schema::TABLES as $table) {
                    if ($table !== 'settings') {
                        $db->run("DELETE FROM $table");
                    }
                }
                // The wipe markers of removed people (ids only) go: no
                // member is left for them to be about.
                $db->run('DELETE FROM settings WHERE k LIKE ?', [Moderation::WIPED_PREFIX . '%']);
                $db->setSetting('community_deleted_at', Clock::now());
            }, $me['addr_key'], $me['token_hash']);
        if ($result === 'locked') {
            throw new ApiError('locked', 'too many attempts; try again later', 423);
        }
        if ($result === 'wrong') {
            throw new ApiError('bad_pin', 'that is not the current pin', 403);
        }
        return Response::json(['ok' => true]);
    }
}
