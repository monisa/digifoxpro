<?php
// Digifox PDF Store: setup page (pdf-store/setup.php). No GitHub secrets or File Manager needed.
//   1. "Email me a setup code" sends a one-time code to ADMIN_EMAIL (info@). Only that mailbox can unlock this page.
//   2. The code unlocks the page in this browser for 30 minutes. Then you can:
//      - save the Razorpay keys: they are checked with Razorpay, then written to ~/.digifox-razorpay
//        (outside public_html), the file the store reads. Use it again later to switch to live keys.
//      - upload the PDFs: each is saved under its catalogue name in ~/pdf-store-files/ (not on the web).
// A code works for 15 minutes and allows 5 tries; a new code can be sent every 2 minutes.
// The keys are never shown on this page, emailed or logged. info@ is told when the page is unlocked and when keys are saved.
require __DIR__ . '/lib.php';

const CODE_MINUTES   = 15;
const CODE_TRIES     = 5;
const CODE_GAP       = 120;        // seconds between "send me a code" emails
const UNLOCK_MINUTES = 30;
const MAX_UPLOAD     = 30000000;   // bytes per PDF

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('dfp_setup');
session_set_cookie_params(['lifetime' => 0, 'path' => '/pdf-store/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

$codeFile = orders_dir() . '/.setup-code.json';
function code_state($f) { return @is_readable($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; }
function save_state($f, $s) { file_put_contents($f, json_encode($s), LOCK_EX); @chmod($f, 0600); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function mask_email($e) { [$u, $d] = explode('@', $e); return substr($u, 0, 2) . str_repeat('•', max(1, strlen($u) - 2)) . '@' . $d; }
function ip() { return $_SERVER['REMOTE_ADDR'] ?? '?'; }
function unlocked() { return ($_SESSION['until'] ?? 0) > time(); }
function kb($n) { return $n >= 1000000 ? round($n / 1000000, 1) . ' MB' : round($n / 1000) . ' KB'; }

$msg = []; $err = [];
$state = code_state($codeFile);
$codePending = !empty($state['exp']) && $state['exp'] > time() && ($state['tries'] ?? 0) < CODE_TRIES;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!from_own_site()) { http_response_code(403); exit('Forbidden'); }
    $a = (string)($_POST['a'] ?? '');
    // Actions on the unlocked page also need this browser's form token.
    if (in_array($a, ['keys', 'upload', 'capi', 'lock'], true) && (!unlocked() || !hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['t'] ?? '')))) {
        $a = ''; $err[] = 'This page is locked. Please unlock it again with a new code.';
    }

    if ($a === 'send') {
        if (!empty($state['sent']) && time() - $state['sent'] < CODE_GAP) {
            $err[] = 'A code was sent less than 2 minutes ago. Check the inbox (and spam folder) of ' . mask_email(ADMIN_EMAIL) . '.';
        } else {
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no 0/O or 1/I
            $code = '';
            for ($i = 0; $i < 10; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            $text = "Someone opened the PDF Store setup page and asked for a code.\n\n"
                  . "Setup code: $code\n\n"
                  . 'It works for ' . CODE_MINUTES . ' minutes, on ' . SITE . "/pdf-store/setup.php\n"
                  . 'Requested: ' . date('d M Y, h:i A') . ' IST from IP ' . ip() . "\n\n"
                  . "If this was not you, ignore this email: nothing changes without the code.\n";
            if (send_text(ADMIN_EMAIL, 'PDF Store setup code', $text)) {
                save_state($codeFile, ['hash' => password_hash($code, PASSWORD_DEFAULT), 'exp' => time() + CODE_MINUTES * 60, 'tries' => 0, 'sent' => time()]);
                $codePending = true;
                $msg[] = 'Code sent to ' . mask_email(ADMIN_EMAIL) . '. It works for ' . CODE_MINUTES . ' minutes. Check the spam folder too.';
            } else {
                $err[] = 'Could not send the email: ' . ($GLOBALS['dfp_mail_error'] ?? 'unknown error') . '. Please tell your developer this message.';
            }
        }
    }

    if ($a === 'unlock') {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['code'] ?? '')));
        if (!$codePending) {
            @unlink($codeFile); $codePending = false;
            $err[] = 'That code has expired or was tried too many times. Please send a new code.';
        } elseif (!password_verify($code, $state['hash'] ?? '')) {
            $state['tries'] = ($state['tries'] ?? 0) + 1; save_state($codeFile, $state);
            $left = CODE_TRIES - $state['tries'];
            $err[] = $left > 0 ? "Wrong code. $left tries left." : 'Wrong code. Please send a new code.';
            if ($left <= 0) { @unlink($codeFile); $codePending = false; }
        } else {
            @unlink($codeFile); $codePending = false;
            session_regenerate_id(true);
            $_SESSION['until'] = time() + UNLOCK_MINUTES * 60;
            $_SESSION['csrf']  = bin2hex(random_bytes(16));
            send_text(ADMIN_EMAIL, 'PDF Store setup page unlocked',
                'The PDF Store setup page was unlocked with an emailed code on ' . date('d M Y, h:i A') . ' IST from IP ' . ip() . ".\n");
            $msg[] = 'Unlocked for ' . UNLOCK_MINUTES . ' minutes in this browser.';
        }
    }

    if ($a === 'lock') { $_SESSION = []; session_destroy(); $msg[] = 'Locked.'; }

    if ($a === 'keys') {
        $id     = trim((string)($_POST['key_id'] ?? ''));
        $secret = trim((string)($_POST['key_secret'] ?? ''));
        $hook   = trim((string)($_POST['webhook'] ?? ''));
        if (!preg_match('/^rzp_(test|live)_[A-Za-z0-9]+$/', $id)) {
            $err[] = 'The Key ID should start with rzp_test_ or rzp_live_.';
        } elseif ($secret === '' || preg_match('/\s/', $secret) || preg_match('/\s/', $hook)) {
            $err[] = 'Please paste the Key Secret (and webhook secret, if any) without spaces.';
        } else {
            // Check the keys with Razorpay before saving them.
            $ch = curl_init('https://api.razorpay.com/v1/orders?count=1');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => "$id:$secret", CURLOPT_TIMEOUT => 20]);
            curl_exec($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($http === 401) {
                $err[] = 'Razorpay did not accept this Key ID and Key Secret. Copy both again from Razorpay → Account & Settings → API Keys (same mode: test or live).';
            } elseif ($http !== 200) {
                $err[] = "Could not reach Razorpay to check the keys (HTTP $http). Please try again in a minute.";
            } else {
                $f = home_dir() . '/.digifox-razorpay';
                $old = umask(077);
                $ok = file_put_contents($f . '.tmp', "$id\n$secret\n$hook\n", LOCK_EX) !== false && rename($f . '.tmp', $f);
                umask($old);
                if ($ok) {
                    @chmod($f, 0600);
                    $mode = strpos($id, 'rzp_test_') === 0 ? 'TEST' : 'LIVE';
                    send_text(ADMIN_EMAIL, "PDF Store: Razorpay $mode keys saved",
                        "The Razorpay $mode keys for the PDF Store were saved through the setup page on " . date('d M Y, h:i A') . ' IST'
                        . ' from IP ' . ip() . ".\n\nIf this was not you, contact your developer and replace the keys in Razorpay.\n");
                    $msg[] = "Keys saved. The PDF Store now takes payments with your $mode keys"
                           . ($mode === 'TEST' ? ' (no real money is charged).' : ' (real payments).')
                           . ($hook === '' ? ' No webhook secret was saved.' : ' Webhook secret saved.');
                } else {
                    error_log('digifox pdf-store: setup could not write the key file');
                    $err[] = 'Could not save the keys on the server. Please tell your developer.';
                }
            }
        }
    }

    if ($a === 'capi') {
        $token = trim((string)($_POST['capi_token'] ?? ''));
        $test  = strtoupper(trim((string)($_POST['capi_test'] ?? '')));
        $old   = meta_capi_settings();
        if ($token === '' && $old) $token = $old['token'];   // keep the saved token when only the test code changes
        if (!empty($_POST['capi_off'])) {
            @unlink(home_dir() . '/.digifox-meta-capi');
            $msg[] = 'Conversions API switched off. Purchases are now tracked by the browser pixel only.';
        } elseif ($token === '' || preg_match('/\s/', $token)) {
            $err[] = 'Please paste the Conversions API access token (no spaces).';
        } elseif ($test !== '' && !preg_match('/^TEST\w+$/', $test)) {
            $err[] = 'The test event code looks like TEST12345 (from Events Manager → Test events). Leave it empty for real use.';
        } else {
            [$http, $res] = meta_graph('GET', META_PIXEL_ID, ['fields' => 'id,name', 'access_token' => $token]);
            if ($http !== 200 || ($res['id'] ?? '') !== META_PIXEL_ID) {
                $err[] = 'Meta did not accept this token for pixel ' . META_PIXEL_ID . ': ' . rtrim($res['error']['message'] ?? "HTTP $http", '.') . '. Generate it in Events Manager → this pixel → Settings → Conversions API.';
            } else {
                $f = home_dir() . '/.digifox-meta-capi';
                $o = umask(077);
                $ok = file_put_contents($f . '.tmp', "$token\n$test\n", LOCK_EX) !== false && rename($f . '.tmp', $f);
                umask($o);
                if ($ok) {
                    @chmod($f, 0600);
                    $msg[] = 'Conversions API on for pixel "' . ($res['name'] ?? META_PIXEL_ID) . '".'
                           . ($test !== '' ? " Test code $test is active: purchases show under Test events and do NOT count for your ads. Remove it when you have checked." : ' Purchases are now also sent from the server.');
                } else {
                    $err[] = 'Could not save the token on the server. Please tell your developer.';
                }
            }
        }
    }

    if ($a === 'upload') {
        $dir = home_dir() . '/pdf-store-files';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $n = 0;
        foreach (PRODUCTS as $pid => $p) {
            if (!empty($p['bundle'])) continue;
            $u = $_FILES['f_' . $pid] ?? null;
            if (!$u || ($u['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
            if ($u['error'] !== UPLOAD_ERR_OK) { $err[] = "{$p['title']}: the upload failed (error {$u['error']}). The file may be too big."; continue; }
            if ($u['size'] > MAX_UPLOAD) { $err[] = "{$p['title']}: the file is bigger than " . kb(MAX_UPLOAD) . '.'; continue; }
            $fh = fopen($u['tmp_name'], 'rb'); $head = (string)fread($fh, 5); fclose($fh);
            if ($head !== '%PDF-') { $err[] = "{$p['title']}: that file is not a PDF."; continue; }
            $dest = product_path($p['file']);
            if (move_uploaded_file($u['tmp_name'], $dest . '.tmp') && rename($dest . '.tmp', $dest)) {
                @chmod($dest, 0600); $n++;
            } else {
                $err[] = "{$p['title']}: could not save the file on the server.";
            }
        }
        if ($n) $msg[] = "$n PDF" . ($n > 1 ? 's' : '') . ' uploaded.';
        elseif (!$err) $err[] = 'Choose at least one PDF to upload.';
        if ($n && product_file('starter-kit') === null && !class_exists('ZipArchive')) $err[] = 'The bundle cannot be built on this server (ZipArchive missing). Please tell your developer.';
    }
}

$k = razorpay_keys();
$now = $k ? (strpos($k['id'], 'rzp_test_') === 0 ? 'TEST keys saved (no real money).' : 'LIVE keys saved (real payments).') : 'No working keys yet (' . razorpay_status() . ').';
$files = []; $have = 0; $single = 0;
foreach (PRODUCTS as $pid => $p) {
    if (!empty($p['bundle'])) continue;
    $single++;
    $f = product_path($p['file']);
    $files[$pid] = is_file($f) ? kb(filesize($f)) . ', ' . date('d M, h:i A', filemtime($f)) : null;
    if ($files[$pid]) $have++;
}
$open = unlocked();
$capi = meta_capi_settings();
$capiNow = $capi ? ('on' . ($capi['test'] !== '' ? ' (TEST code ' . $capi['test'] . ' active: not counted for ads)' : '')) : 'off';
?><!doctype html>
<html lang="en-IN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>PDF Store setup</title>
<style>
body{font-family:Roboto,Arial,sans-serif;background:#F5F3EF;color:#1d1f24;margin:0;padding:40px 16px;line-height:1.55}
.b{max-width:560px;margin:auto;background:#fff;border-radius:20px;padding:28px;border-top:6px solid #E98A1E}
h1{font-size:24px;margin:0 0 6px}h2{font-size:18px;margin:26px 0 8px;padding-top:18px;border-top:1px solid #eee}p{margin:0 0 14px}.mut{color:#5d6370;font-size:14px}
label{display:block;font-weight:700;font-size:14px;margin:12px 0 4px}
input{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #ddd;border-radius:10px;font:inherit}
input[type=file]{padding:8px;font-size:13px}
button{margin-top:16px;width:100%;border:0;border-radius:999px;padding:13px;background:#E98A1E;color:#15171C;font:700 15px Roboto,Arial,sans-serif;cursor:pointer}
button.ln{background:none;color:#c2691a;font-weight:500;margin-top:8px}
.ok{background:#e8f6ec;color:#17622f;padding:12px;border-radius:10px;margin-bottom:10px}.er{background:#fdecec;color:#a11;padding:12px;border-radius:10px;margin-bottom:10px}
.st{font-size:13px;background:#FDF1E3;padding:10px 12px;border-radius:10px;margin-bottom:16px}a{color:#c2691a}
.fr{border:1px solid #eee;border-radius:12px;padding:10px 12px;margin-bottom:8px}.fr b{display:block;font-size:14px}.fr small{display:block;font-size:12px;margin:2px 0 6px}.y{color:#17622f}.n{color:#a11}
</style></head><body><div class="b">
<h1>PDF Store setup</h1>
<p class="mut">Save the Razorpay keys and upload the PDFs. Only someone with access to <?= h(mask_email(ADMIN_EMAIL)) ?> can unlock this page.</p>
<div class="st">Payments: <?= h($now) ?><br>PDFs on the server: <?= $have ?> of <?= $single ?><?= $have === $single ? ' (bundle ready)' : '' ?><br>Meta Conversions API: <?= h($capiNow) ?></div>
<?php foreach ($msg as $m): ?><div class="ok"><?= h($m) ?></div><?php endforeach; ?>
<?php foreach ($err as $m): ?><div class="er"><?= h($m) ?></div><?php endforeach; ?>

<?php if (!$open && !$codePending): ?>
  <form method="post"><input type="hidden" name="a" value="send">
  <p>Step 1: we email a one-time code to <?= h(mask_email(ADMIN_EMAIL)) ?>.</p>
  <button type="submit">Email me a setup code</button></form>
<?php elseif (!$open): ?>
  <form method="post" autocomplete="off"><input type="hidden" name="a" value="unlock">
  <p>Step 2: enter the code from the email.</p>
  <label for="code">Setup code</label><input id="code" name="code" required autocomplete="one-time-code" autocapitalize="characters">
  <button type="submit">Unlock</button></form>
  <form method="post"><input type="hidden" name="a" value="send"><button class="ln" type="submit">Send a new code</button></form>
<?php else: ?>
  <p class="mut">Unlocked until <?= h(date('h:i A', $_SESSION['until'])) ?>.</p>

  <h2>1. Razorpay keys</h2>
  <form method="post" autocomplete="off"><input type="hidden" name="a" value="keys"><input type="hidden" name="t" value="<?= h($_SESSION['csrf']) ?>">
  <p class="mut">From Razorpay → Account &amp; Settings → API Keys. Test keys (rzp_test_) charge no real money; live keys (rzp_live_) take real payments.</p>
  <label for="key_id">Key ID</label><input id="key_id" name="key_id" required placeholder="rzp_live_… or rzp_test_…" value="<?= h($_POST['key_id'] ?? '') ?>">
  <label for="key_secret">Key Secret</label><input id="key_secret" name="key_secret" type="password" required>
  <label for="webhook">Webhook secret (optional)</label><input id="webhook" name="webhook" type="password">
  <button type="submit">Check and save the keys</button></form>

  <h2>2. PDF files</h2>
  <form method="post" enctype="multipart/form-data"><input type="hidden" name="a" value="upload"><input type="hidden" name="t" value="<?= h($_SESSION['csrf']) ?>">
  <p class="mut">Choose the PDF for each product (you can upload several at once). A new upload replaces the old file. The bundle ZIP is made automatically from these.</p>
  <?php foreach (PRODUCTS as $pid => $p): if (!empty($p['bundle'])) continue; ?>
    <div class="fr"><b><?= h($p['title']) ?> · ₹<?= (int)$p['price'] ?></b>
    <small class="<?= $files[$pid] ? 'y' : 'n' ?>"><?= $files[$pid] ? '✓ On the server (' . h($files[$pid]) . ')' : '✗ Not uploaded yet' ?></small>
    <input type="file" name="f_<?= h($pid) ?>" accept="application/pdf,.pdf" aria-label="PDF for <?= h($p['title']) ?>"></div>
  <?php endforeach; ?>
  <button type="submit">Upload the chosen PDFs</button></form>

  <h2>3. Meta Conversions API</h2>
  <form method="post" autocomplete="off"><input type="hidden" name="a" value="capi"><input type="hidden" name="t" value="<?= h($_SESSION['csrf']) ?>">
  <p class="mut">Sends each purchase to Meta from the server too, so sales are counted even with ad blockers. Get the token in Events Manager → pixel <?= h(META_PIXEL_ID) ?> → Settings → Conversions API → Generate access token.<?= $capi ? ' Leave the token empty to keep the saved one.' : '' ?></p>
  <label for="capi_token">Access token</label><input id="capi_token" name="capi_token" type="password" <?= $capi ? '' : 'required' ?>>
  <label for="capi_test">Test event code (optional, only while testing)</label><input id="capi_test" name="capi_test" placeholder="TEST12345" value="<?= h($capi['test'] ?? '') ?>">
  <button type="submit">Check and save</button>
  <?php if ($capi): ?><button class="ln" type="submit" name="capi_off" value="1" formnovalidate>Switch the Conversions API off</button><?php endif; ?>
  </form>

  <form method="post"><input type="hidden" name="a" value="lock"><input type="hidden" name="t" value="<?= h($_SESSION['csrf']) ?>"><button class="ln" type="submit">Lock this page now</button></form>
  <p style="margin-top:14px"><a href="./">Open the PDF Store</a></p>
<?php endif; ?>
</div></body></html>
