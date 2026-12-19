<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane\Handlers;

use Sane\ApiError;
use Sane\Clock;
use Sane\Db;
use Sane\Jpeg;
use Sane\Purge;
use Sane\Request;
use Sane\Response;
use Sane\Text;
use Sane\Throttle;

final class Messages
{
    /** Posts per person per minute (second sweep M1); a classroom talks slower. */
    public const POSTS_PER_MINUTE = 30;
    public const MAX_BODY_CHARS = 4000;
    public const MAX_THUMB_CHARS = 14000;   // ~10 KB JPEG as base64
    public const MAX_IMAGE_CHARS = 410000;  // ~300 KB JPEG as base64
    /**
     * Pixels a side. The app sends at most 1280 (image) and 96 (thumb), see
     * lib/media/image_prep.dart; these leave room for a change there. The
     * byte caps above do not bound the decoded size: a JPEG header can
     * declare 30000 x 30000 in a few bytes, and every phone that rendered
     * the thumbnail would try to allocate gigabytes (audit M2).
     */
    public const MAX_IMAGE_EDGE = 2560;
    public const MAX_THUMB_EDGE = 256;

    /**
     * True for bytes that start like a JPEG and whose frame header declares
     * at most [maxEdge] pixels a side. getimagesizefromstring is core PHP
     * (no GD) and reads only the header, never decoding the picture.
     */
    private static function isJpegWithin(string $bytes, int $maxEdge): bool
    {
        if (!str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return false;
        }
        $info = @getimagesizefromstring($bytes);
        return $info !== false && $info[2] === IMAGETYPE_JPEG
            && $info[0] >= 1 && $info[1] >= 1 && $info[0] <= $maxEdge && $info[1] <= $maxEdge;
    }

    /**
     * A base64 JPEG as POST /messages takes one, checked the same way and
     * returned as the bytes Jpeg::clean keeps: 413 too_large past
     * [maxChars], 400 bad_image for anything that is not a whole JPEG of at
     * most [maxEdge] pixels a side. For a report's copy from the reporter's
     * phone (Reports), which must meet the rules a post does.
     */
    public static function cleanPicture(mixed $b64, int $maxChars, int $maxEdge): string
    {
        if (!is_string($b64)) {
            throw new ApiError('bad_image', 'a picture must be base64', 400);
        }
        if (strlen($b64) > $maxChars) {
            throw new ApiError('too_large', 'image is too large', 413);
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || $bytes === '' || !self::isJpegWithin($bytes, $maxEdge)) {
            throw new ApiError('bad_image', "a picture must be a JPEG of at most $maxEdge pixels a side", 400);
        }
        $clean = Jpeg::clean($bytes, intdiv($maxChars, 4) * 3);
        if ($clean === null) {
            throw new ApiError('bad_image', 'a picture must be a whole JPEG', 400);
        }
        return $clean;
    }

    public static function post(Db $db, Request $req, array $options): Response
    {
        // Ids are the client's UUIDs (Request::id); the route patterns accept
        // the same alphabet, so nothing stored here is ever unaddressable.
        (new Throttle($db))->take('post:' . $req->user['id'], self::POSTS_PER_MINUTE, Throttle::WRITE_WINDOW,
            Throttle::WRITE_WINDOW, Throttle::slowDown());
        $msgId = $req->id('msgId');
        $channelId = $req->id('channelId');
        $kind = $req->str('kind', 8);
        if ($msgId === null || $channelId === null
                || !in_array($kind, ['text', 'image', 'reply'], true)) {
            throw new ApiError('bad_message', 'msgId, channelId and a known kind are required', 400);
        }
        if (!Channels::isApproved($db, $req->user['id'], $channelId)) {
            throw new ApiError('not_a_member', 'not an approved member of that channel', 403);
        }
        $body = $req->str('body', self::MAX_BODY_CHARS + 1);
        if (mb_strlen($body) > self::MAX_BODY_CHARS) {
            throw new ApiError('too_large', 'message is too long', 413);
        }
        // No body may reverse or re-embed what follows it (U+202A to U+202E)
        // or hold a control other than tab and line breaks: they are
        // stripped, as the app already does. Isolates, the proper way to
        // embed right-to-left text, stay. Then a text or reply must still
        // say something visible (audit L16, second sweep L2).
        $body = Text::cleanBody($body);
        if ($kind !== 'image' && Text::isBlank($body)) {
            throw new ApiError('bad_message', 'a message needs visible text', 400);
        }
        $thumb = $kind === 'image' ? $req->str('thumb', self::MAX_THUMB_CHARS + 1) : null;
        $rawImage = $req->json['image'] ?? '';
        $image = $kind === 'image' && is_string($rawImage) ? $rawImage : '';
        if ($kind === 'image' && (strlen($image) > self::MAX_IMAGE_CHARS || strlen((string) $thumb) > self::MAX_THUMB_CHARS)) {
            throw new ApiError('too_large', 'image is too large', 413);
        }
        $bytes = $kind === 'image' ? base64_decode($image, true) : false;
        if ($kind === 'image' && ($bytes === false || $bytes === '')) {
            throw new ApiError('bad_image', 'image must be base64', 400);
        }
        // Served back as image/jpeg, so it must be one: the app only ever
        // encodes JPEG (image_prep.dart), and anything else is someone
        // trying to store a different kind of file under that label. The
        // thumbnail is echoed to every member by /sync, so it gets the same check.
        if ($kind === 'image' && !self::isJpegWithin($bytes, self::MAX_IMAGE_EDGE)) {
            throw new ApiError('bad_image', 'image must be a JPEG of at most ' . self::MAX_IMAGE_EDGE . ' pixels a side', 400);
        }
        $thumbBytes = $kind === 'image' ? base64_decode((string) $thumb, true) : false;
        if ($kind === 'image' && ($thumbBytes === false || !self::isJpegWithin($thumbBytes, self::MAX_THUMB_EDGE))) {
            throw new ApiError('bad_image', 'thumb must be a JPEG of at most ' . self::MAX_THUMB_EDGE . ' pixels a side', 400);
        }
        if ($kind === 'image') {
            // Stored as only what draws them: no EXIF (where it was taken),
            // no comment, nothing after the end (second sweep L9).
            $bytes = Jpeg::clean($bytes, intdiv(self::MAX_IMAGE_CHARS, 4) * 3);
            $thumbBytes = Jpeg::clean($thumbBytes, intdiv(self::MAX_THUMB_CHARS, 4) * 3);
            if ($bytes === null || $thumbBytes === null) {
                throw new ApiError('bad_image', 'image and thumb must each be a whole JPEG', 400);
            }
            $thumb = base64_encode($thumbBytes);
        }
        $quote = $req->json['quote'] ?? null;
        if ($kind === 'reply' && (!is_array($quote) || !is_string($quote['msgId'] ?? null) || !Request::isId($quote['msgId'])
                || !is_string($quote['sender'] ?? null)
                || !is_string($quote['snippet'] ?? ''))) {
            throw new ApiError('bad_quote', 'a reply needs its quote', 400);
        }
        $now = Clock::now();
        // The client's time is kept for thread order but clamped to the window so a
        // wrong clock cannot post into the future or behind the retention line.
        $sentAt = Clock::fromIso($req->str('sentAt', 40)) ?? $now;
        $sentAt = max(Purge::cutoff(), min($sentAt, Clock::minus(-300)));

        try {
            $duplicate = $db->transaction(function (Db $db) use ($msgId, $channelId, $kind, $body, $quote, $thumb, $bytes, $sentAt, $req) {
            // First statement takes the seq lock (A2's rule). A plain read
            // before it would fix the snapshot and turn a concurrent post's
            // commit into a 1020 error here instead of a wait.
            $seq = $db->nextSeq();
            // Keyed on id AND channel, so a message is never silently dropped
            // as a "duplicate" of one in another channel. (It does tell the
            // sender that the id exists somewhere; ids are UUIDs, so that says
            // nothing anyone could use.) A consumed seq on the duplicate path
            // leaves a gap, which is harmless: the cursor is "greater than".
            // The membership check that counts, under the seq lock: the one
            // before the transaction is only a fast refusal. Without this, a
            // post in flight while the moderator removed its sender still
            // landed (measured).
            if ($db->one("SELECT 1 FROM memberships WHERE channel_id = ? AND user_id = ? AND state = 'approved' LOCK IN SHARE MODE",
                    [$channelId, $req->user['id']]) === null) {
                throw new ApiError('not_a_member', 'not an approved member of that channel', 403);
            }
            // A message the purge already took is still the same message: a
            // late retry is a duplicate, not a new post (second sweep L6).
            // And so is one the moderator removed: a resend never brings it
            // back (safety tools §2).
            $existing = $db->one('SELECT channel_id FROM messages WHERE id = ?', [$msgId])
                ?? $db->one('SELECT channel_id FROM purged_messages WHERE id = ?', [$msgId])
                ?? $db->one('SELECT channel_id FROM removed_messages WHERE id = ?', [$msgId]);
            if ($existing !== null) {
                if ($existing['channel_id'] !== $channelId) {
                    throw new ApiError('bad_message', 'that id belongs elsewhere', 409);
                }
                return true;
            }
            // received_at is read only after nextSeq() (above) holds the seq lock. With
            // approve doing the same (Moderation::decide), approvals and posts
            // are totally ordered: a message either commits before the approval
            // and is older than approved_at, or after it with a later seq than
            // any cursor the member could hold. Reading the clock before the lock
            // let a message be newer than approved_at yet below the member's
            // cursor, and so never delivered.
            $now = Clock::now();
            // A reply to a message the moderator removed keeps its words,
            // but the quote is blanked as the removal blanked the ones
            // already here: the phone copies the quoted words into the
            // reply, and a reply written before its sync heard of the
            // removal would bring them back. Read under the seq lock, so a
            // removal either came first and is seen here, or comes after
            // and blanks this row itself.
            $quoteGone = $kind === 'reply'
                && $db->one('SELECT 1 FROM removed_messages WHERE id = ?', [$quote['msgId']]) !== null;
            $db->run('INSERT INTO messages (id, seq, channel_id, user_id, kind, body, quote_msg_id, quote_sender, quote_snippet,
                        quote_is_image, thumb, sent_at, received_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $msgId, $seq, $channelId, $req->user['id'], $kind, $body,
                $kind === 'reply' ? mb_substr((string) $quote['msgId'], 0, 36) : null,
                $kind === 'reply' ? ($quoteGone ? '' : mb_substr(Text::cleanName((string) $quote['sender']), 0, 40)) : null,
                $kind === 'reply' ? ($quoteGone ? '' : mb_substr(Text::cleanBody((string) ($quote['snippet'] ?? '')), 0, 512)) : null,
                $kind === 'reply' ? ($quoteGone ? 0 : (int) (bool) ($quote['isImage'] ?? false)) : null,
                $thumb, $sentAt, $now,
            ]);
            if ($bytes !== false) {
                $db->run('INSERT INTO message_images (msg_id, data) VALUES (?, ?)', [$msgId, $bytes]);
            }
            return false;
            });
        } catch (\PDOException $e) {
            // Two retries of the same message racing past the SELECT: the
            // primary key settles it, and both callers hear "it is there".
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            $other = $db->one('SELECT channel_id FROM messages WHERE id = ?', [$msgId]);
            if ($other === null) {
                throw $e;
            }
            if ($other['channel_id'] !== $channelId) {
                throw new ApiError('bad_message', 'that id belongs elsewhere', 409);
            }
            $duplicate = true;
        }
        return Response::json(['msgId' => $msgId, 'duplicate' => $duplicate]);
    }

    public static function image(Db $db, Request $req, array $options): Response
    {
        $row = $db->one('SELECT i.data FROM message_images i JOIN messages m ON m.id = i.msg_id
                         JOIN memberships mb ON mb.channel_id = m.channel_id AND mb.user_id = ? AND mb.state = \'approved\'
                         WHERE m.id = ? AND m.received_at >= mb.approved_at AND m.received_at > ?',
            [$req->user['id'], $req->params['msgId'], Purge::cutoff()]);
        if ($row === null) {
            throw new ApiError('expired', 'no picture to show', 404);
        }
        return Response::bytes($row['data'], 'image/jpeg');
    }

    /** Row -> wire shape, shared with Sync. */
    public static function toJson(array $m): array
    {
        return [
            'msgId' => $m['id'],
            'channelId' => $m['channel_id'],
            'userId' => $m['user_id'],
            'senderName' => $m['sender_name'],
            // When the sender's account was made, for the app's "new member"
            // badge: someone a member does not know yet is told apart.
            'senderCreatedAt' => isset($m['sender_created_at']) ? Clock::iso($m['sender_created_at']) : null,
            'sentAt' => Clock::iso($m['sent_at']),
            'kind' => $m['kind'],
            'body' => $m['body'],
            'quote' => $m['quote_msg_id'] === null ? null : [
                'msgId' => $m['quote_msg_id'],
                'sender' => $m['quote_sender'],
                'snippet' => $m['quote_snippet'] ?? '',
                'isImage' => (int) $m['quote_is_image'] === 1,
            ],
            'thumb' => $m['thumb'],
            'hasImage' => (int) $m['has_image'] === 1,
        ];
    }
}
