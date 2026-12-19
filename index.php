<?php
// SaneChitChat community server. Copyright (C) 2026 BlueValente LLC.
// SPDX-License-Identifier: GPL-3.0-only
declare(strict_types=1);
require __DIR__ . '/src/bootstrap.php';
// No page says which PHP runs it (expose_php cannot be set in .user.ini).
header_remove('X-Powered-By');
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$address = $scheme . '://' . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
$name = 'SaneChitChat';
// A missing config.php is a fatal on require, not an exception, so test first.
if (is_file(Sane\configPath())) {
    try {
        $config = require Sane\configPath();
        $db = new Sane\Db($config['dsn'], $config['user'], $config['password']);
        $name = $db->setting('community_name') ?? $name;
    } catch (\Throwable) {
        // Database down: still show the address.
    }
}
$qr = '';
try {
    $qr = Sane\Qr::svg($address);
} catch (\Throwable) {
    // An address too long for a code: the page still shows it as text.
}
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
