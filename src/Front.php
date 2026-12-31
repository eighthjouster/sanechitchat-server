<?php
// SaneChitChat community server. Copyright (C) 2027 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);

namespace Sane;

/**
 * The two public entry points, driven by a caller that supplies the config:
 * api.php and index.php load config.php and call these; a host serving many
 * communities calls them with a config array of its own.
 */
final class Front
{
    private const MAX_BODY = 2 * 1024 * 1024;

    /**
     * Answers one API request. $config null means not installed. $route, when
     * given, replaces App::routePath($_SERVER, $_GET) (the caller has already
     * stripped its own path segment).
     */
    public static function api(?array $config, ?string $route = null): void
    {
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
            throw new \ErrorException($str, 0, $no, $file, $line);
        });

        $headers = function_exists('getallheaders') ? getallheaders() : [];
        // Some FastCGI setups strip Authorization; .htaccess re-exports it as an env var.
        if (!isset($headers['Authorization']) && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers['Authorization'] = $_SERVER['HTTP_AUTHORIZATION'];
        }
        // The config comes first, so that even the answers given before App runs
        // carry the headers every answer does, CORS included (second sweep L10).
        $early = static function (int $status, string $code, string $message) use ($config, $headers): void {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            foreach (App::baseHeaders($config ?? [], $headers) as $k => $v) {
                header("$k: $v");
            }
            echo Response::encode(['error' => $code, 'message' => $message]);
        };
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX_BODY) {
            $early(413, 'too_large', 'request body over 2 MB');
            return;
        }
        // Content-Length is the cheap gate; a chunked body arrives without one
        // (measured: a 9 MB chunked POST walked straight past the check above and a
        // 70 MB one died in memory_limit as an uncatchable fatal). So the read itself
        // is capped at one byte over the limit and refused on overflow.
        $body = @file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1); $body = $body === false ? '' : $body; // not ?:, which would turn a body of "0" into '' // @: a temp-file warning here would be an uncaught ErrorException, outside App's catch-all
        if (strlen($body) > self::MAX_BODY) {
            $early(413, 'too_large', 'request body over 2 MB');
            return;
        }

        if ($config === null) {
            // Uploaded but not set up: say so in the shape the app understands.
            $early(503, 'not_installed', 'open setup.php first');
            return;
        }
        try {
            $db = Db::fromConfig($config);
        } catch (\Throwable $e) {
            // Database down or credentials rotated: still JSON, still parseable.
            error_log('sanechat: ' . get_class($e) . ': ' . $e->getMessage());
            $early(503, 'server_error', 'the community is not answering');
            return;
        }
        $app = new App($db, $config);
        // PATH_INFO is the normal route carrier; ?r=<route> the fallback (App::routePath).
        $query = $_GET;
        $path = App::routePath($_SERVER, $query);
        unset($query['r']);
        if ($route !== null) {
            $path = $route;
        }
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
            echo is_array($res->body) ? Response::encode($res->body) : $res->body;
        }
        // A 204 has no body; PHP still adds its default text/html Content-Type
        // header, which browsers ignore on a preflight.
    }

    /** Prints the community's web page for $address. */
    public static function page(?array $config, string $address): void
    {
        // No page says which PHP runs it (expose_php cannot be set in .user.ini).
        header_remove('X-Powered-By');
        $name = 'SaneChitChat';
        if ($config !== null) {
            try {
                $name = Db::fromConfig($config)->setting('community_name') ?? $name;
            } catch (\Throwable) {
                // Database down: still show the address.
            }
        }
        echo self::pageHtml($name, $address);
    }

    /** The page's HTML alone. */
    public static function pageHtml(string $name, string $address): string
    {
        $qr = '';
        try {
            $qr = Qr::svg($address);
        } catch (\Throwable) {
            // An address too long for a code: the page still shows it as text.
        }
        ob_start();
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($name) ?></title>
<style>body{font-family:system-ui,sans-serif;max-width:32rem;margin:3rem auto;padding:0 1rem;color:#2b2a26;background:#f7f4ee}
code{display:block;padding:.75rem;background:#fff;border:1px solid #d9d4c7;border-radius:.5rem;word-break:break-all}
button{margin-top:.75rem;padding:.6rem 1rem;border:0;border-radius:.5rem;background:#4b6b4f;color:#fff;font-size:1rem}
#c{min-height:1.5em;margin:.5rem 0 0;color:#4b6b4f;font-weight:600}
.qr{width:14rem;max-width:100%;margin:0 auto 1rem}.qr svg{display:block;width:100%;height:auto;border-radius:.5rem}
@media print{button,#c,script{display:none}}</style></head>
<body>
<h1><?= htmlspecialchars($name) ?></h1>
<p>This is a SaneChitChat community. Open SaneChitChat and enter this address on the Community address screen. On a phone already in a community, go to Settings, then Change community.</p>
<code id="a"><?= htmlspecialchars($address) ?></code>
<button type="button" id="copy">Copy the address</button>
<p id="c" role="status" aria-live="polite"></p>
<?php if ($qr !== '') { ?><p>Or scan this code with Scan a code on that screen:</p>
<div class="qr"><?= $qr ?></div>
<?php } ?>
<script>
// "Copied!" under the button once the copy worked; if the browser refuses
// (no clipboard access), say how to copy by hand instead.
document.getElementById('copy').addEventListener('click', function () {
  var note = document.getElementById('c');
  var text = document.getElementById('a').textContent;
  var done = function () { note.textContent = 'Copied!'; };
  // Older way, for browsers without (or refusing) the clipboard API.
  var fallback = function () {
    var t = document.createElement('textarea');
    t.value = text;
    t.setAttribute('readonly', '');
    t.style.position = 'fixed';
    t.style.opacity = '0';
    document.body.appendChild(t);
    t.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(t);
    note.textContent = ok ? 'Copied!' : 'Could not copy. Select the address above and copy it.';
  };
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(done, fallback);
  } else {
    fallback();
  }
});
</script>
</body></html>
<?php
        return (string) ob_get_clean();
    }
}
