<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';

// Nothing but JSON may reach the wire: a PHP warning printed before the body
// would break the client's parser, so warnings become exceptions and the
// catch-all in App turns them into a 500.
ini_set('display_errors', '0');
// No page says which PHP runs it (expose_php cannot be set in .user.ini).
header_remove('X-Powered-By');
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    // Deprecations stay log lines: a future PHP minor must not turn every
    // request into a 500 until someone edits code.
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($str, 0, $no, $file, $line);
});

const MAX_BODY = 2 * 1024 * 1024;
$headers = function_exists('getallheaders') ? getallheaders() : [];
// Some FastCGI setups strip Authorization; .htaccess re-exports it as an env var.
if (!isset($headers['Authorization']) && isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $headers['Authorization'] = $_SERVER['HTTP_AUTHORIZATION'];
}
// The config first, so that even the answers given before App runs carry
// the headers every answer does, CORS included (second sweep L10).
$config = null;
if (is_file(Sane\configPath())) {
    try {
        $config = require Sane\configPath();
    } catch (\Throwable $e) {
        $config = null;
    }
}
$early = static function (int $status, string $code, string $message) use (&$config, $headers): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    foreach (Sane\App::baseHeaders(is_array($config) ? $config : [], $headers) as $k => $v) {
        header("$k: $v");
    }
    echo Sane\Response::encode(['error' => $code, 'message' => $message]);
    exit;
};
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX_BODY) {
    $early(413, 'too_large', 'request body over 2 MB');
}
// Content-Length is the cheap gate; a chunked body arrives without one
// (measured: a 9 MB chunked POST walked straight past the check above and a
// 70 MB one died in memory_limit as an uncatchable fatal). So the read itself
// is capped at one byte over the limit and refused on overflow.
$body = @file_get_contents('php://input', false, null, 0, MAX_BODY + 1); $body = $body === false ? '' : $body; // not ?:, which would turn a body of "0" into '' // @: a temp-file warning here would be an uncaught ErrorException, outside App's catch-all
if (strlen($body) > MAX_BODY) {
    $early(413, 'too_large', 'request body over 2 MB');
}

if (!is_file(Sane\configPath())) {
    // Uploaded but not set up: say so in the shape the app understands.
    $early(503, 'not_installed', 'open setup.php first');
}
try {
    if (!is_array($config)) {
        throw new \RuntimeException('config.php does not return the settings');
    }
    $db = new Sane\Db($config['dsn'], $config['user'], $config['password']);
} catch (\Throwable $e) {
    // Database down or credentials rotated: still JSON, still parseable.
    error_log('sanechat: ' . get_class($e) . ': ' . $e->getMessage());
    $early(503, 'server_error', 'the community is not answering');
}
$app = new Sane\App($db, $config);
// PATH_INFO is the normal route carrier; ?r=<route> the fallback (App::routePath).
$query = $_GET;
$path = Sane\App::routePath($_SERVER, $query);
unset($query['r']);
$res = $app->handle(
    $_SERVER['REQUEST_METHOD'],
    $path,
    $headers,
    $body,
    $query,
    $_SERVER['REMOTE_ADDR'] ?? '',
);
http_response_code($res->status);
foreach ($res->headers as $k => $v) {
    header("$k: $v");
}
if ($res->status !== 204) {
    header('Content-Type: ' . $res->contentType);
    echo is_array($res->body) ? Sane\Response::encode($res->body) : $res->body;
}
// A 204 has no body; PHP still adds its default text/html Content-Type
// header, which browsers ignore on a preflight.
