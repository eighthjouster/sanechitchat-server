<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\Auth;
use Sane\Db;
use Sane\Purge;
use Sane\Request;
use Sane\Response;

final class Sync
{
    /**
     * Messages per page, and the most the whole page's JSON may come to,
     * reactions included (ruled after the second sweep's review). A message
     * is at most about 33 KB of JSON (a 14,000 character thumbnail, a 4,000
     * character caption of 4-byte emoji and a quote), so a page is cut at
     * PAGE_BYTES as well as at PAGE_MESSAGES and PAGE_REACTIONS, always
     * keeping one item: about 8 s on a slow (1 Mbit/s) connection, inside
     * the app's 20 second timeout, whatever the channel holds (second sweep
     * M1, M2; docs/server.md has the measured sizes). The app follows `more`
     * for several pages per poll, so a phone away for a day still catches
     * up in one or two polls.
     */
    public const PAGE_MESSAGES = 100;
    public const PAGE_BYTES = 1000000;
    /** Reactions per page: each person may react once to each message, so one member could otherwise fill a page without limit (M1). */
    public const PAGE_REACTIONS = 2000;

    public static function get(Db $db, Request $req, array $options): Response
    {
        Purge::maybeRun($db);
        $since = max(0, (int) ($req->query['since'] ?? 0));
        $me = $req->user['id'];
        $cutoff = Purge::cutoff();

        return $db->transaction(function (Db $db) use ($since, $me, $cutoff, $req, $options) {
            // First read in the transaction fixes the snapshot; see A2 for why this
            // counter, read here, is a safe cursor.
            $cursor = (int) $db->setting('seq');
            // The counter only grows, so a phone ahead of it is talking to a
            // community restored from an older copy: answer as from the
            // start and say so, or what was posted since the restore would
            // fall below that phone's cursor for good (audit L9). A restore
            // the counter has already overtaken cannot be told apart.
            $reset = $since > $cursor;
            if ($reset) {
                $since = 0;
            }
            // One more than a page, to learn whether there is more.
            $rows = $db->all('SELECT m.*, COALESCE(u.username, u.removed_name) AS sender_name, u.created_at AS sender_created_at, (mi.msg_id IS NOT NULL) AS has_image
                FROM messages m
                JOIN memberships mb ON mb.channel_id = m.channel_id AND mb.user_id = ? AND mb.state = \'approved\'
                JOIN users u ON u.id = m.user_id
                LEFT JOIN message_images mi ON mi.msg_id = m.id
                WHERE m.seq > ? AND m.received_at >= mb.approved_at AND m.received_at > ?
                ORDER BY m.seq
                LIMIT ' . (self::PAGE_MESSAGES + 1), [$me, $since, $cutoff]);
            $reactionRows = Reactions::since($db, $me, $since, $cursor, $cutoff, self::PAGE_REACTIONS + 1);
            $page = [
                'cursor' => $cursor,
                'more' => false,
                'reset' => $reset,
                'me' => Auth::meJson($req->user, $options),
                'poll' => [
                    'activeChatSeconds' => (int) ($db->setting('poll_active_chat_seconds') ?? 4),
                    'channelListSeconds' => (int) ($db->setting('poll_channel_list_seconds') ?? 15),
                ],
                'channels' => Channels::myChannels($db, $me),
                'messages' => [],
                'reactions' => [],
                // People the moderator removed, by id, so phones can mark what
                // they wrote: someone new may take the name, and only the id
                // tells the two apart (pass-2 review P5). A removal holds a
                // seq, so it is sent once, on the page whose range holds it,
                // with no time window (re-review Q1, Q2). Read here for the
                // whole range, an upper bound on the page's own, and cut below.
                'removedUserIds' => $db->all(
                    'SELECT id, removed_seq FROM users WHERE removed_seq > ? AND removed_seq <= ? ORDER BY removed_seq',
                    [$since, $cursor]),
                // Messages the moderator removed, by id, so phones delete
                // their copies (safety tools §2). The same range rule as
                // removedUserIds, with no time window, for every channel this
                // person has a membership in, whatever its state: someone
                // who left still holds that channel's history.
                'removedMessages' => $db->all(
                    'SELECT r.id, r.removed_seq FROM removed_messages r
                     WHERE r.removed_seq > ? AND r.removed_seq <= ?
                       AND r.channel_id IN (SELECT channel_id FROM memberships WHERE user_id = ?)
                     ORDER BY r.removed_seq',
                    [$since, $cursor, $me]),
                // People removed with "also remove everything they wrote",
                // by id: phones delete every message of theirs they hold,
                // history the server already purged included. The removal's
                // seq, kept in a settings row (Moderation::WIPED_PREFIX), under
                // the same range rule as removedUserIds.
                'wipedUserIds' => array_map(static fn(array $w) => [
                        'id' => substr($w['k'], strlen(Moderation::WIPED_PREFIX)), 'removed_seq' => (int) $w['value']],
                    array_values(array_filter($db->all('SELECT k, value FROM settings WHERE k LIKE ? ORDER BY k',
                        [Moderation::WIPED_PREFIX . '%']),
                        static fn(array $w) => (int) $w['value'] > $since && (int) $w['value'] <= $cursor))),
            ];
            // Messages and reactions in seq order, until a limit: the 101st
            // message, the 2,001st reaction, or the whole page's JSON passing
            // PAGE_BYTES (always at least one item). Whenever a page is cut,
            // the cursor covers only what it carries: the last item in it.
            // Messages, reactions and removals share the range (since,
            // cursor], so nothing between two pages is skipped.
            $bytes = strlen(Response::encode(['removedUserIds' => array_column($page['removedUserIds'], 'id'),
                'removedMessages' => array_column($page['removedMessages'], 'id'),
                'wipedUserIds' => array_column($page['wipedUserIds'], 'id')] + $page)) + 32;
            $m = 0;
            $r = 0;
            $taken = 0;
            while ($m < count($rows) || $r < count($reactionRows)) {
                $isMessage = $r >= count($reactionRows)
                    || ($m < count($rows) && (int) $rows[$m]['seq'] < $reactionRows[$r]['seq']);
                if ($isMessage ? $m === self::PAGE_MESSAGES : $r === self::PAGE_REACTIONS) {
                    $page['more'] = true; // a sentinel: one more than a page
                    break;
                }
                $item = $isMessage ? Messages::toJson($rows[$m]) : array_diff_key($reactionRows[$r], ['seq' => 0]);
                $seq = $isMessage ? (int) $rows[$m]['seq'] : $reactionRows[$r]['seq'];
                $size = strlen(Response::encode($item)) + 1;
                if ($taken > 0 && $bytes + $size > self::PAGE_BYTES) {
                    $page['more'] = true;
                    break;
                }
                $page[$isMessage ? 'messages' : 'reactions'][] = $item;
                $bytes += $size;
                $taken++;
                $isMessage ? $m++ : $r++;
                $last = $seq;
            }
            unset($rows, $reactionRows);
            if ($page['more']) {
                $page['cursor'] = $last;
            }
            $page['removedUserIds'] = array_column(array_filter($page['removedUserIds'],
                static fn(array $u) => (int) $u['removed_seq'] <= $page['cursor']), 'id');
            $page['removedMessages'] = array_column(array_filter($page['removedMessages'],
                static fn(array $r) => (int) $r['removed_seq'] <= $page['cursor']), 'id');
            $page['wipedUserIds'] = array_column(array_filter($page['wipedUserIds'],
                static fn(array $w) => $w['removed_seq'] <= $page['cursor']), 'id');
            return Response::json($page);
        });
    }
}
