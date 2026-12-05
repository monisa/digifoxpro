<?php
// Digifox PDF Store: one-time setup page for the Razorpay keys (pdf-store/setup.php).
// Use it to save the keys (and later to switch from test keys to live keys) without
// GitHub secrets or File Manager.
//   1. "Email me a setup code" sends a one-time code to ADMIN_EMAIL (info@). Only that mailbox can unlock this page.
//   2. Enter the code and the keys. The keys are checked with Razorpay, then written to
//      ~/.digifox-razorpay (outside public_html), the file the store reads.
// A code works for 15 minutes and allows 5 tries; a new code can be sent every 2 minutes.
// The keys are never shown on this page, emailed or logged.
require __DIR__ . '/lib.php';

const CODE_MINUTES = 15;
const CODE_TRIES   = 5;
const CODE_GAP     = 120;   // seconds between "send me a code" emails

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

$codeFile = orders_dir() . '/.setup-code.json';
function code_state($f) { return @is_readable($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []; }
function save_state($f, $s) { file_put_contents($f, json_encode($s), LOCK_EX); @chmod($f, 0600); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function mask_email($e) { [$u, $d] = explode('@', $e); return substr($u, 0, 2) . str_repeat('•', max(1, strlen($u) - 2)) . '@' . $d; }

$msg = ''; $err = ''; $step = 1;
$state = code_state($codeFile);
if (!empty($state['exp']) && $state['exp'] > time() && ($state['tries'] ?? 0) < CODE_TRIES) $step = 2;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!from_own_site()) { http_response_code(403); exit('Forbidden'); }
    $a = (string)($_POST['a'] ?? '');

    if ($a === 'send') {
        if (!empty($state['sent']) && time() - $state['sent'] < CODE_GAP) {
            $err = 'A code was sent less than 2 minutes ago. Check the inbox (and spam folder) of ' . mask_email(ADMIN_EMAIL) . '.';
            $step = 2;
        } else {
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no 0/O or 1/I
            $code = '';
            for ($i = 0; $i < 10; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            $text = "Someone opened the PDF Store setup page and asked for a code to save the Razorpay keys.\n\n"
                  . "Setup code: $code\n\n"
                  . 'It works for ' . CODE_MINUTES . " minutes, on " . SITE . "/pdf-store/setup.php\n"
                  . 'Requested: ' . date('d M Y, h:i A') . " IST from IP " . ($_SERVER['REMOTE_ADDR'] ?? '?') . "\n\n"
                  . "If this was not you, ignore this email: nothing changes without the code.\n";
            if (send_text(ADMIN_EMAIL, 'PDF Store setup code', $text)) {
                save_state($codeFile, ['hash' => password_hash($code, PASSWORD_DEFAULT), 'exp' => time() + CODE_MINUTES * 60, 'tries' => 0, 'sent' => time()]);
                $msg = 'Code sent to ' . mask_email(ADMIN_EMAIL) . '. It works for ' . CODE_MINUTES . ' minutes. Check the spam folder too.';
                $step = 2;
            } else {
                $err = 'Could not send the email. Please try again in a minute.';
            }
        }
    }

    if ($a === 'save') {
        $step = 2;
        $code   = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_POST['code'] ?? '')));
        $id     = trim((string)($_POST['key_id'] ?? ''));
        $secret = trim((string)($_POST['key_secret'] ?? ''));
        $hook   = trim((string)($_POST['webhook'] ?? ''));
        if (empty($state['exp']) || $state['exp'] < time() || ($state['tries'] ?? 0) >= CODE_TRIES) {
            @unlink($codeFile); $state = []; $step = 1;
            $err = 'That code has expired or was tried too many times. Please send a new code.';
        } elseif (!password_verify($code, $state['hash'] ?? '')) {
            $state['tries'] = ($state['tries'] ?? 0) + 1; save_state($codeFile, $state);
            $left = CODE_TRIES - $state['tries'];
            $err = $left > 0 ? "Wrong code. $left tries left." : 'Wrong code. Please send a new code.';
            if ($left <= 0) { @unlink($codeFile); $step = 1; }
        } elseif (!preg_match('/^rzp_(test|live)_[A-Za-z0-9]+$/', $id)) {
            $err = 'The Key ID should start with rzp_test_ or rzp_live_.';
        } elseif ($secret === '' || preg_match('/\s/', $secret) || preg_match('/\s/', $hook)) {
            $err = 'Please paste the Key Secret (and webhook secret, if any) without spaces.';
        } else {
            // Check the keys with Razorpay before saving them.
            $ch = curl_init('https://api.razorpay.com/v1/orders?count=1');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERPWD => "$id:$secret", CURLOPT_TIMEOUT => 20]);
            curl_exec($ch);
            $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($http === 401) {
                $err = 'Razorpay did not accept this Key ID and Key Secret. Copy both again from Razorpay → Account & Settings → API Keys (same mode: test or live).';
            } elseif ($http !== 200) {
                $err = "Could not reach Razorpay to check the keys (HTTP $http). Please try again in a minute.";
            } else {
                $f = home_dir() . '/.digifox-razorpay';
                $old = umask(077);
                $ok = file_put_contents($f . '.tmp', "$id\n$secret\n$hook\n", LOCK_EX) !== false && rename($f . '.tmp', $f);
                umask($old);
                if ($ok) {
                    @chmod($f, 0600);
                    @unlink($codeFile);
                    $mode = strpos($id, 'rzp_test_') === 0 ? 'TEST' : 'LIVE';
                    send_text(ADMIN_EMAIL, "PDF Store: Razorpay $mode keys saved",
                        "The Razorpay $mode keys for the PDF Store were saved through the setup page on " . date('d M Y, h:i A') . " IST"
                        . ' from IP ' . ($_SERVER['REMOTE_ADDR'] ?? '?') . ".\n\nIf this was not you, contact your developer and replace the keys in Razorpay.\n");
                    $msg = "Saved. The PDF Store now takes payments with your $mode keys"
                         . ($mode === 'TEST' ? ' (no real money is charged).' : ' (real payments).')
                         . ($hook === '' ? ' No webhook secret was saved.' : ' Webhook secret saved.');
                    $step = 3;
                } else {
                    error_log('digifox pdf-store: setup could not write the key file');
                    $err = 'Could not save the keys on the server. Please tell your developer.';
                }
            }
        }
    }
}
$status = razorpay_status();
$k = razorpay_keys();
$now = $k ? (strpos($k['id'], 'rzp_test_') === 0 ? 'TEST keys saved (no real money).' : 'LIVE keys saved (real payments).') : 'No working keys yet (' . $status . ').';
?><!doctype html>
<html lang="en-IN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>PDF Store setup</title>
<style>
body{font-family:Roboto,Arial,sans-serif;background:#F5F3EF;color:#1d1f24;margin:0;padding:40px 16px;line-height:1.55}
.b{max-width:480px;margin:auto;background:#fff;border-radius:20px;padding:28px;border-top:6px solid #E98A1E}
h1{font-size:24px;margin:0 0 6px}p{margin:0 0 14px}.mut{color:#5d6370;font-size:14px}
label{display:block;font-weight:700;font-size:14px;margin:12px 0 4px}
input{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #ddd;border-radius:10px;font:inherit}
button{margin-top:16px;width:100%;border:0;border-radius:999px;padding:13px;background:#E98A1E;color:#15171C;font:700 15px Roboto,Arial,sans-serif;cursor:pointer}
.ok{background:#e8f6ec;color:#17622f;padding:12px;border-radius:10px;margin-bottom:14px}.er{background:#fdecec;color:#a11;padding:12px;border-radius:10px;margin-bottom:14px}
.st{font-size:13px;background:#FDF1E3;padding:10px 12px;border-radius:10px;margin-bottom:16px}a{color:#c2691a}
</style></head><body><div class="b">
<h1>PDF Store setup</h1>
<p class="mut">Save the Razorpay keys the store uses. Only someone with access to <?= h(mask_email(ADMIN_EMAIL)) ?> can do this.</p>
<div class="st">Now: <?= h($now) ?></div>
<?php if ($msg): ?><div class="ok"><?= h($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="er"><?= h($err) ?></div><?php endif; ?>

<?php if ($step === 3): ?>
  <p><a href="./">Open the PDF Store</a> and try a purchase. In test mode, pay with UPI ID <b>success@razorpay</b>.</p>
<?php elseif ($step === 1): ?>
  <form method="post"><input type="hidden" name="a" value="send">
  <p>Step 1: we email a one-time setup code to <?= h(mask_email(ADMIN_EMAIL)) ?>.</p>
  <button type="submit">Email me a setup code</button></form>
<?php else: ?>
  <form method="post" autocomplete="off"><input type="hidden" name="a" value="save">
  <p>Step 2: enter the code from the email and your keys from Razorpay → Account &amp; Settings → API Keys.</p>
  <label for="code">Setup code</label><input id="code" name="code" required autocomplete="one-time-code" autocapitalize="characters">
  <label for="key_id">Key ID</label><input id="key_id" name="key_id" required placeholder="rzp_test_…" value="<?= h($_POST['key_id'] ?? '') ?>">
  <label for="key_secret">Key Secret</label><input id="key_secret" name="key_secret" type="password" required>
  <label for="webhook">Webhook secret (optional)</label><input id="webhook" name="webhook" type="password">
  <button type="submit">Check and save the keys</button></form>
  <form method="post"><input type="hidden" name="a" value="send"><button type="submit" style="background:none;color:#c2691a;font-weight:500;margin-top:8px">Send a new code</button></form>
<?php endif; ?>
</div></body></html>
