<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\ApiError;
use Sane\Clock;
use Sane\Db;
use Sane\Purge;
use Sane\Request;
use Sane\Response;
use Sane\Text;
use Sane\Throttle;

/**
 * Reported messages (safety tools §5). A member reports a message to the
 * moderator; the server keeps a copy of it as it has it (text, quote,
 * thumbnail and picture), or, once the purge took it, the copy the
 * reporter's phone sends, marked as such. One row per person per message;
 * the moderator sees them grouped by message, with every reporter and
 * note, and clears a message's reports for good. Kept until cleared: the
 * purge, /me/delete and a removal leave them alone; deleting the community
 * empties the table with the rest. The reported person is never told.
 */
final class Reports
{
    public const PER_HOUR = 10;
    public const MAX_NOTE_CHARS = 500;

    /** The columns of a report but the picture, which is fetched on its own. */
    private const COLUMNS = 'r.id, r.msg_id, r.channel_id, r.channel_name, r.author_id, r.author_name, r.reporter_id,
        r.reporter_name, r.kind, r.body, r.quote_msg_id, r.quote_sender, r.quote_snippet, r.quote_is_image, r.thumb,
        (r.image IS NOT NULL) AS has_image, r.sent_at, r.note, r.from_reporter_phone, r.created_at';
    /** Which of a message's reports holds the copy shown: the server's own before a phone's, then the first. */
    private const COPY_ORDER = 'r.from_reporter_phone, r.created_at, r.id';

    public static function create(Db $db, Request $req, array $options): Response
    {
        $me = $req->user;
        if ($me['role'] === 'moderator') {
            throw new ApiError('moderator_cannot_report', 'the moderator removes messages instead', 403);
        }
        $msgId = $req->id('msgId');
        if ($msgId === null) {
            throw new ApiError('bad_report', 'msgId is required', 400);
        }
        $rawNote = $req->json['note'] ?? '';
        if (!is_string($rawNote) || mb_strlen(trim($rawNote, " \t\n\r")) > self::MAX_NOTE_CHARS) {
            throw new ApiError('bad_note', 'a note is at most ' . self::MAX_NOTE_CHARS . ' characters', 400);
        }
        $note = Text::cleanBody(trim($rawNote, " \t\n\r"));
        // Checked before anything is looked up, so a bad copy is refused
        // the same whether or not the server still has the message.
        $local = array_key_exists('localCopy', $req->json) ? self::localCopy($req->json['localCopy']) : null;

        // The channel the reporter's phone holds the message in, used only
        // for a message the server knows nothing of any more.
        $given = $req->id('channelId');

        $throttle = new Throttle($db);
        $key = 'report:' . $me['id'];
        $throttle->take($key, self::PER_HOUR, 3600, 3600, Throttle::slowDown());
        try {
            $db->transaction(static function (Db $db) use ($me, $msgId, $note, $local, $given) {
                $message = $db->one('SELECT m.*, COALESCE(u.username, u.removed_name) AS author_name, i.data AS image
                    FROM messages m LEFT JOIN users u ON u.id = m.user_id LEFT JOIN message_images i ON i.msg_id = m.id
                    WHERE m.id = ?', [$msgId]);
                $removed = $db->one('SELECT channel_id FROM removed_messages WHERE id = ?', [$msgId]);
                // Past the purge's week of tombstones (or with its author's
                // account deleted) the server knows nothing of a message that
                // phones keep for good: the phone's channel stands in, if it
                // exists, and with nothing of the server's own, the report
                // needs the phone's copy below, as for a purged one.
                $channelId = $message['channel_id'] ?? $removed['channel_id']
                    ?? $db->one('SELECT channel_id FROM purged_messages WHERE id = ?', [$msgId])['channel_id']
                    ?? ($given === null ? null : $db->one('SELECT id FROM channels WHERE id = ?', [$given])['id'] ?? null);
                if ($channelId === null) {
                    throw new ApiError('not_found', 'no such message', 404);
                }
                $membership = $db->one("SELECT approved_at FROM memberships WHERE channel_id = ? AND user_id = ? AND state = 'approved'",
                    [$channelId, $me['id']]);
                // A message from before this person's approval was never
                // theirs to see (the same rule as /sync).
                if ($membership === null || ($message !== null && $message['received_at'] < $membership['approved_at'])) {
                    throw new ApiError('not_a_member', 'not an approved member of that channel', 403);
                }
                if (($message['user_id'] ?? $local['author_id'] ?? null) === $me['id']) {
                    throw new ApiError('own_message', 'that is your own message', 409);
                }
                if ($removed !== null) {
                    return; // the moderator already removed it: nothing left to ask of them
                }
                if ($db->one('SELECT 1 FROM reports WHERE msg_id = ? AND reporter_id = ?', [$msgId, $me['id']]) !== null) {
                    throw new ApiError('already_reported', 'you reported this message already', 409);
                }
                // Past its 24 hours the server no longer vouches for what it
                // holds (every read carries the cutoff), purged or not yet.
                if ($message !== null && $message['received_at'] > Purge::cutoff()) {
                    $copy = [
                        'author_id' => $message['user_id'], 'author_name' => (string) $message['author_name'],
                        'kind' => $message['kind'], 'body' => $message['body'],
                        'quote_msg_id' => $message['quote_msg_id'], 'quote_sender' => $message['quote_sender'],
                        'quote_snippet' => $message['quote_snippet'], 'quote_is_image' => $message['quote_is_image'],
                        'thumb' => $message['thumb'], 'image' => $message['image'], 'sent_at' => $message['sent_at'],
                        'from_reporter_phone' => 0,
                    ];
                } elseif ($local !== null) {
                    $copy = $local + ['from_reporter_phone' => 1];
                    // The copy names its author twice, by id and by name, and
                    // the moderator's "Remove <name>" acts on the id: the
                    // name shown is the account's own, so the two cannot
                    // point at different people. An id that names nobody
                    // (never, or an account since deleted) is not kept, so
                    // no "Remove person" is offered; the copy's name stays,
                    // as it does when the account's old name was let go.
                    $author = $copy['author_id'] === null ? null
                        : $db->one('SELECT username, removed_name FROM users WHERE id = ?', [$copy['author_id']]);
                    if ($author === null) {
                        $copy['author_id'] = null;
                    } else {
                        $copy['author_name'] = $author['username'] ?? $author['removed_name'] ?? $copy['author_name'];
                    }
                } else {
                    throw new ApiError('local_copy_needed', 'the server no longer has this message; send the copy on the phone', 409);
                }
                $channelName = $db->one('SELECT name FROM channels WHERE id = ?', [$channelId])['name'] ?? '';
                $db->run('INSERT INTO reports (id, msg_id, channel_id, channel_name, author_id, author_name, reporter_id, reporter_name,
                            kind, body, quote_msg_id, quote_sender, quote_snippet, quote_is_image, thumb, image, sent_at, note,
                            from_reporter_phone, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                    \Sane\uuid(), $msgId, $channelId, $channelName, $copy['author_id'], $copy['author_name'],
                    $me['id'], (string) $me['username'], $copy['kind'], $copy['body'], $copy['quote_msg_id'],
                    $copy['quote_sender'], $copy['quote_snippet'], $copy['quote_is_image'], $copy['thumb'], $copy['image'],
                    $copy['sent_at'], $note, $copy['from_reporter_phone'], Clock::now(),
                ]);
            });
        } catch (ApiError $e) {
            // Only a report that was taken counts toward the ten an hour.
            $throttle->giveBack($key, self::PER_HOUR);
            throw $e;
        } catch (\PDOException $e) {
            $throttle->giveBack($key, self::PER_HOUR);
            // Two of the same report racing past the check: the unique key settles it.
            if ($e->getCode() === '23000') {
                throw new ApiError('already_reported', 'you reported this message already', 409);
            }
            throw $e;
        }
        return Response::json(['ok' => true]);
    }

    /**
     * Has this person reported [msgId] already? `{reported: bool}`, read
     * only, so the app can say so before it opens the note dialog. The
     * rules of `create` that need no copy: never the moderator, the channel
     * found the same way (the phone's `?channelId=` standing in for a
     * message the server knows nothing of), and an approved member of it.
     * Not counted toward the ten an hour.
     */
    public static function mine(Db $db, Request $req, array $options): Response
    {
        $me = $req->user;
        if ($me['role'] === 'moderator') {
            throw new ApiError('moderator_cannot_report', 'the moderator removes messages instead', 403);
        }
        $msgId = $req->params['msgId'];
        $raw = $req->query['channelId'] ?? null;
        $given = is_string($raw) && Request::isId($raw) ? $raw : null;
        $message = $db->one('SELECT channel_id, received_at FROM messages WHERE id = ?', [$msgId]);
        $channelId = $message['channel_id']
            ?? $db->one('SELECT channel_id FROM removed_messages WHERE id = ?', [$msgId])['channel_id']
            ?? $db->one('SELECT channel_id FROM purged_messages WHERE id = ?', [$msgId])['channel_id']
            ?? ($given === null ? null : $db->one('SELECT id FROM channels WHERE id = ?', [$given])['id'] ?? null);
        if ($channelId === null) {
            throw new ApiError('not_found', 'no such message', 404);
        }
        $membership = $db->one("SELECT approved_at FROM memberships WHERE channel_id = ? AND user_id = ? AND state = 'approved'",
            [$channelId, $me['id']]);
        if ($membership === null || ($message !== null && $message['received_at'] < $membership['approved_at'])) {
            throw new ApiError('not_a_member', 'not an approved member of that channel', 403);
        }
        $reported = $db->one('SELECT 1 AS x FROM reports WHERE msg_id = ? AND reporter_id = ?', [$msgId, $me['id']]) !== null;
        return Response::json(['reported' => $reported]);
    }

    /**
     * The reporter's phone's copy of a message the purge took, held to the
     * rules POST /messages holds a post to: {kind, body, senderName,
     * senderId?, sentAt, quote?, thumb?, image?}. Returned as report columns.
     */
    private static function localCopy(mixed $c): array
    {
        if (!is_array($c) || array_is_list($c) && $c !== []) {
            throw new ApiError('bad_report', 'localCopy must be an object', 400);
        }
        $kind = $c['kind'] ?? null;
        if (!in_array($kind, ['text', 'image', 'reply'], true)) {
            throw new ApiError('bad_message', 'a known kind is required', 400);
        }
        $body = is_string($c['body'] ?? null) ? trim($c['body'], " \t\n\r") : '';
        if (mb_strlen($body) > Messages::MAX_BODY_CHARS) {
            throw new ApiError('too_large', 'message is too long', 413);
        }
        $body = Text::cleanBody($body);
        if ($kind !== 'image' && Text::isBlank($body)) {
            throw new ApiError('bad_message', 'a message needs visible text', 400);
        }
        $senderId = $c['senderId'] ?? null;
        if ($senderId !== null && (!is_string($senderId) || !Request::isId($senderId))) {
            throw new ApiError('bad_report', 'senderId is not an id', 400);
        }
        $quote = $c['quote'] ?? null;
        if ($kind === 'reply' && (!is_array($quote) || !is_string($quote['msgId'] ?? null) || !Request::isId($quote['msgId'])
                || !is_string($quote['sender'] ?? null) || !is_string($quote['snippet'] ?? ''))) {
            throw new ApiError('bad_quote', 'a reply needs its quote', 400);
        }
        $thumb = null;
        $image = null;
        if ($kind === 'image') {
            if (isset($c['thumb'])) {
                $thumb = base64_encode(Messages::cleanPicture($c['thumb'], Messages::MAX_THUMB_CHARS, Messages::MAX_THUMB_EDGE));
            }
            if (isset($c['image'])) {
                $image = Messages::cleanPicture($c['image'], Messages::MAX_IMAGE_CHARS, Messages::MAX_IMAGE_EDGE);
            }
        }
        $sentAt = Clock::fromIso(is_string($c['sentAt'] ?? null) ? mb_substr($c['sentAt'], 0, 40) : null) ?? Clock::now();
        return [
            'author_id' => $senderId,
            'author_name' => mb_substr(Text::cleanName(is_string($c['senderName'] ?? null) ? $c['senderName'] : ''), 0, 40),
            'kind' => $kind,
            'body' => $body,
            'quote_msg_id' => $kind === 'reply' ? $quote['msgId'] : null,
            'quote_sender' => $kind === 'reply' ? mb_substr(Text::cleanName($quote['sender']), 0, 40) : null,
            'quote_snippet' => $kind === 'reply' ? mb_substr(Text::cleanBody((string) ($quote['snippet'] ?? '')), 0, 512) : null,
            'quote_is_image' => $kind === 'reply' ? (int) (bool) ($quote['isImage'] ?? false) : null,
            'thumb' => $thumb,
            'image' => $image,
            'sent_at' => $sentAt,
        ];
    }

    /**
     * Every reported message, newest report first, each once with the copy
     * (the server's own before a phone's) and every reporter and note in
     * the order they came. `removed`: the moderator already removed it, so
     * the app offers no "Remove message". `authorPresent`: the author still
     * has an account and was not removed, so "Remove person" can act.
     * `authorRemoved`: the moderator removed the author (their row stays,
     * nameless); false for an account its owner deleted (no row), so the
     * app can tell a report the moderator acted on from one still open.
     */
    public static function list(Db $db, Request $req, array $options): Response
    {
        $rows = $db->all('SELECT ' . self::COLUMNS . ', (rm.id IS NOT NULL) AS removed,
                (u.id IS NOT NULL AND u.username IS NOT NULL) AS author_present,
                (u.id IS NOT NULL AND u.username IS NULL) AS author_removed
            FROM reports r LEFT JOIN removed_messages rm ON rm.id = r.msg_id LEFT JOIN users u ON u.id = r.author_id
            ORDER BY ' . self::COPY_ORDER);
        $groups = [];
        foreach ($rows as $r) {
            $id = $r['msg_id'];
            $groups[$id] ??= ['copy' => $r, 'reporters' => [], 'latest' => ''];
            $groups[$id]['reporters'][] = $r;
            $groups[$id]['latest'] = max($groups[$id]['latest'], $r['created_at']);
        }
        uasort($groups, static fn(array $a, array $b) => strcmp($b['latest'], $a['latest']));
        $out = [];
        foreach ($groups as $g) {
            $c = $g['copy'];
            $reporters = $g['reporters'];
            usort($reporters, static fn(array $a, array $b) => strcmp($a['created_at'], $b['created_at']));
            $out[] = [
                'msgId' => $c['msg_id'],
                'channelId' => $c['channel_id'],
                'channelName' => $c['channel_name'],
                'authorId' => $c['author_id'],
                'authorName' => $c['author_name'],
                'authorPresent' => (int) $c['author_present'] === 1,
                'authorRemoved' => (int) $c['author_removed'] === 1,
                'kind' => $c['kind'],
                'body' => $c['body'],
                'quote' => $c['quote_msg_id'] === null ? null : [
                    'msgId' => $c['quote_msg_id'],
                    'sender' => $c['quote_sender'] ?? '',
                    'snippet' => $c['quote_snippet'] ?? '',
                    'isImage' => (int) $c['quote_is_image'] === 1,
                ],
                'thumb' => $c['thumb'],
                'hasImage' => (int) $c['has_image'] === 1,
                'sentAt' => Clock::iso($c['sent_at']),
                'fromReporterPhone' => (int) $c['from_reporter_phone'] === 1,
                'removed' => (int) $c['removed'] === 1,
                'reportedAt' => Clock::iso($g['latest']),
                'reporters' => array_map(static fn(array $r) => [
                    'userId' => $r['reporter_id'],
                    'name' => $r['reporter_name'],
                    'note' => $r['note'],
                    'reportedAt' => Clock::iso($r['created_at']),
                ], $reporters),
            ];
        }
        return Response::json(['reports' => $out]);
    }

    /** The picture of the copy `list` shows for that message: image/jpeg, or 404 not_found. */
    public static function image(Db $db, Request $req, array $options): Response
    {
        $row = $db->one('SELECT r.image FROM reports r WHERE r.msg_id = ? ORDER BY ' . self::COPY_ORDER . ' LIMIT 1',
            [$req->params['msgId']]);
        if ($row === null || $row['image'] === null) {
            throw new ApiError('not_found', 'no picture in that report', 404);
        }
        return Response::bytes($row['image'], 'image/jpeg');
    }

    /** Deletes every report of that message and its copies, for good. A repeat is ok too. */
    public static function clear(Db $db, Request $req, array $options): Response
    {
        $db->run('DELETE FROM reports WHERE msg_id = ?', [$req->params['msgId']]);
        return Response::json(['ok' => true]);
    }
}
