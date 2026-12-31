<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
namespace Sane;

use Sane\Handlers\Account;
use Sane\Handlers\Channels;
use Sane\Handlers\Community;
use Sane\Handlers\Info;
use Sane\Handlers\Messages;
use Sane\Handlers\Moderation;
use Sane\Handlers\Reactions;
use Sane\Handlers\Reports;
use Sane\Handlers\Sync;

final class App
{
    /** [method, pattern, handler, auth: none|user|moderator] — Tasks 2–6 add rows. */
    private const ROUTES = [
        ['GET', '#^/info\z#', [Info::class, 'get'], 'none'],
        ['POST', '#^/register\z#', [Account::class, 'register'], 'none'],
        ['POST', '#^/names/check\z#', [Account::class, 'checkName'], 'none'],
        ['POST', '#^/login\z#',    [Account::class, 'login'],    'none'],
        ['POST', '#^/logout\z#',   [Account::class, 'logout'],   'user'],
        ['POST', '#^/channels\z#',                       [Channels::class, 'create'],  'moderator'],
        ['POST', '#^/channels/join\z#',                  [Channels::class, 'join'],    'user'],
        ['GET',  '#^/channels/search\z#',                [Channels::class, 'search'],  'user'],
        ['POST', '#^/channels/(?<channelId>[a-z0-9-]{1,36})/leave\z#', [Channels::class, 'leave'], 'user'],
        ['POST', '#^/channels/(?<channelId>[a-z0-9-]{1,36})/color\z#', [Channels::class, 'setColor'], 'moderator'],
        ['POST', '#^/channels/(?<channelId>[a-z0-9-]{1,36})/delete\z#', [Channels::class, 'delete'], 'moderator'],
        ['POST', '#^/channels/(?<channelId>[a-z0-9-]{1,36})/passcode\z#', [Channels::class, 'setPasscode'], 'moderator'],
        ['GET',  '#^/moderation\z#',                     [Moderation::class, 'view'],  'moderator'],
        ['GET',  '#^/moderation/settings\z#',            [Moderation::class, 'getSettings'], 'moderator'],
        ['PUT',  '#^/moderation/settings\z#',            [Moderation::class, 'putSettings'], 'moderator'],
        ['POST', '#^/moderation/members\z#',             [Moderation::class, 'decide'], 'moderator'],
        ['POST', '#^/me/pin\z#',      [Account::class, 'changePin'], 'user'],
        ['POST', '#^/me/password\z#', [Account::class, 'changePassword'], 'user'],
        ['POST', '#^/me/name\z#',     [Account::class, 'changeName'], 'user'],
        ['POST', '#^/me/keep-pin\z#', [Account::class, 'keepPin'],   'user'],
        ['POST', '#^/me/failed-seen\z#', [Account::class, 'failedSeen'], 'user'],
        ['POST', '#^/me/delete\z#',  [Account::class, 'deleteMe'],  'user'],
        ['POST', '#^/community/delete\z#', [Community::class, 'delete'], 'moderator'],
        ['POST', '#^/moderation/people/(?<userId>[a-z0-9-]{1,36})/reset-pin\z#', [Moderation::class, 'resetPin'], 'moderator'],
        ['POST', '#^/moderation/people/(?<userId>[a-z0-9-]{1,36})/allow-rename\z#', [Moderation::class, 'allowRename'], 'moderator'],
        ['POST', '#^/moderation/people/(?<userId>[a-z0-9-]{1,36})/remove\z#',    [Moderation::class, 'removePerson'], 'moderator'],
        ['POST', '#^/moderation/people/(?<userId>[a-z0-9-]{1,36})/make-moderator\z#', [Moderation::class, 'makeModerator'], 'moderator'],
        ['POST', '#^/moderation/messages/(?<msgId>[a-z0-9-]{1,36})/remove\z#', [Moderation::class, 'removeMessage'], 'moderator'],
        ['POST', '#^/reports\z#',                           [Reports::class, 'create'], 'user'],
        ['GET',  '#^/reports/(?<msgId>[a-z0-9-]{1,36})/mine\z#',  [Reports::class, 'mine'],   'user'],
        ['GET',  '#^/moderation/reports\z#',                [Reports::class, 'list'],   'moderator'],
        ['GET',  '#^/moderation/reports/(?<msgId>[a-z0-9-]{1,36})/image\z#', [Reports::class, 'image'], 'moderator'],
        ['POST', '#^/moderation/reports/(?<msgId>[a-z0-9-]{1,36})/clear\z#', [Reports::class, 'clear'], 'moderator'],
        ['POST', '#^/messages\z#',                          [Messages::class, 'post'],  'user'],
        ['GET',  '#^/messages/(?<msgId>[a-z0-9-]{1,36})/image\z#',   [Messages::class, 'image'], 'user'],
        ['PUT',  '#^/reactions/(?<msgId>[a-z0-9-]{1,36})\z#',    [Reactions::class, 'put'],  'user'],
        ['GET',  '#^/sync\z#',                             [Sync::class, 'get'],       'user'],
    ];

    /** What a moderator who must create a password may still do. */
    private const BEFORE_PASSWORD = [
        [Account::class, 'changePassword'],
        [Account::class, 'logout'],
    ];

    public function __construct(public readonly Db $db, public readonly array $options = []) {}

    public function handle(string $method, string $path, array $headers, string $body, array $query,
        string $remoteAddr = ''): Response
    {
        try {
            $res = $this->dispatch($method, $path, $headers, $body, $query, $remoteAddr);
        } catch (\Throwable $e) {
            // Never a PHP fatal page: that would leak paths and a stack trace
            // to anyone, and hand the app something it cannot parse.
            error_log('sanechat: ' . get_class($e) . ': ' . $e->getMessage());
            $res = Response::error('server_error', 'something went wrong', 500);
        }
        $res->headers += self::baseHeaders($this->options, $headers);
        return $res;
    }

    /**
     * What every answer carries, those api.php gives before App runs (413,
     * 503) included (second sweep L10): nosniff, no-store, and CORS for a
     * listed origin. [options] is the config, or [] when there is none.
     */
    public static function baseHeaders(array $options, array $headers): array
    {
        return [
            'X-Content-Type-Options' => 'nosniff',
            // Every answer is one person's view, pictures included: no
            // browser or host cache may keep it (audit L6).
            'Cache-Control' => 'no-store',
        ] + self::cors($options, $headers);
    }

    /**
     * The route of a request: PATH_INFO, the normal carrier, or ?r=<route>
     * for a host whose PHP handler does not pass it (see A10). An empty
     * PATH_INFO counts as none: some FastCGI setups always pass the key,
     * empty, and the fallback was then ignored on exactly the hosts it is
     * for (second sweep L5).
     */
    public static function routePath(array $server, array $get): string
    {
        $pathInfo = $server['PATH_INFO'] ?? '';
        if (is_string($pathInfo) && $pathInfo !== '') {
            return $pathInfo;
        }
        $route = is_string($get['r'] ?? null) ? $get['r'] : '';
        return '/' . ltrim($route, '/');
    }

    /**
     * CORS headers for an Origin listed in config's `cors_origins`, and none
     * for anyone else. The phone apps never send an Origin; only the web
     * build (a test tool) needs this. With `*`, any page could use its
     * visitors' browsers to register junk accounts or spend sign-in guesses
     * from their addresses (audit L5).
     */
    private static function cors(array $options, array $headers): array
    {
        $origin = array_change_key_case($headers, CASE_LOWER)['origin'] ?? '';
        $allowed = $options['cors_origins'] ?? [];
        if (!is_string($origin) || $origin === '' || !is_array($allowed) || !in_array($origin, $allowed, true)) {
            return [];
        }
        return [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, OPTIONS',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
        ];
    }

    private function dispatch(string $method, string $path, array $headers, string $body, array $query,
        string $remoteAddr): Response
    {
        // A preflight, on any path: 204, with the CORS headers handle() adds
        // only for a listed origin.
        if ($method === 'OPTIONS') {
            return new Response(204, '');
        }
        // A database made by an older version of this code (no migrations:
        // the schema changed under it) would fail on some routes with a bare
        // 500. Say what it is instead, to the app and in the log.
        // One read for both rows this checks before any route.
        $flags = array_column($this->db->all(
            "SELECT k, value FROM settings WHERE k IN ('schema_version', 'community_deleted_at')"), 'value', 'k');
        $version = $flags['schema_version'] ?? null;
        if ($version !== (string) Schema::VERSION) {
            error_log("sanechat: database schema $version, this code needs " . Schema::VERSION
                . '; install into an empty database, or for a dev database run php bin/fixture.php reset');
            return Response::error('schema_outdated', 'the database was made by another version of SaneChat', 503);
        }
        // The moderator deleted the community (Community::delete): nothing
        // is left to answer for, /info included. 410 rather than 404, so a
        // phone can tell this apart from a wrong address and stop for good.
        if (isset($flags['community_deleted_at'])) {
            return Response::error('community_deleted', 'the moderator deleted this community', 410);
        }
        $path = '/' . trim($path, '/');
        $lower = array_change_key_case($headers, CASE_LOWER);
        foreach (self::ROUTES as [$m, $pattern, $handler, $auth]) {
            if ($m !== $method || !preg_match($pattern, $path, $captures)) {
                continue;
            }
            $json = [];
            if ($body !== '') {
                $json = json_decode($body, true);
                // Only an object is a body. Checked on the text, because a
                // JSON array and the object {"0":"x"} both decode to PHP
                // arrays and cannot be told apart afterwards.
                if (!is_array($json) || ltrim($body)[0] !== '{') {
                    return Response::error('bad_json', 'body is not a JSON object', 400);
                }
            }
            $params = array_filter($captures, 'is_string', ARRAY_FILTER_USE_KEY);
            $req = new Request($method, $path, $params, $query, $json, $lower, remoteAddr: $remoteAddr);
            try {
                if ($auth !== 'none') {
                    $req->user = (new Auth($this->db, $this->options))->userFor($req->bearer(), Throttle::addressKey($remoteAddr));
                    if ($req->user === null) {
                        return Response::error('unauthorized', 'sign in again', 401);
                    }
                    if ($auth === 'moderator' && $req->user['role'] !== 'moderator') {
                        return Response::error('not_moderator', 'moderator only', 403);
                    }
                    // The host requires a password and this moderator still
                    // has a PIN: creating one, or signing out, is all they
                    // may do until they have (Auth::mustChoosePassword).
                    if (!in_array($handler, self::BEFORE_PASSWORD, true)
                        && Auth::mustChoosePassword($req->user, $this->options)) {
                        return Response::error('password_needed', 'create a password before anything else', 403);
                    }
                }
                return $handler($this->db, $req, $this->options);
            } catch (ApiError $e) {
                return Response::error($e->errorCode, $e->getMessage(), $e->status);
            }
        }
        return Response::error('not_found', "no route for $method $path", 404);
    }
}
