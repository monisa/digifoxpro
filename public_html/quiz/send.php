<?php
// Digifox Quiz mailer. Lives in the same folder as the quiz page (quiz/index.html).
// It stores nothing: it only sends the emails described below.
//
// Sending: through Hostinger SMTP as info@digifoxprosolutions.com, so the emails are
// DKIM-signed and pass SPF/DMARC (PHP's mail() sends unsigned from the web server,
// which is why the certificate emails were landing in spam).
// The mailbox password is NOT in this file or in the repository. It is read from
// SMTP_PASSWORD_FILE in the hosting account's home folder (outside public_html), which the
// "Publish website" GitHub Action writes from the repository secret INFO_MAIL_PASSWORD.
// If that file is missing, the emails fall back to mail() as before.

const ADMIN_EMAIL   = 'info@digifoxprosolutions.com';   // gets the "started" and "review screenshot" notices
const FROM_EMAIL    = 'info@digifoxprosolutions.com';   // must be a real mailbox on this hosting account
const FROM_NAME     = 'Digifox Pro Solutions';
const ALLOWED_HOSTS = ['digifoxprosolutions.com', 'www.digifoxprosolutions.com']; // where the quiz page lives
const PASS_MARK     = 12;
const TOTAL         = 15;

const SMTP_HOST          = 'smtp.hostinger.com';
const SMTP_PORT          = 465;                        // SSL
const SMTP_USER          = 'info@digifoxprosolutions.com';
const SMTP_PASSWORD_FILE = '.digifox-smtp-password';   // in the home folder, e.g. /home/u311568037/

date_default_timezone_set('Asia/Kolkata');
header('Content-Type: application/json; charset=utf-8');

function out($ok, $code = 200) {
    http_response_code($code);
    // On failure, say which step failed (no passwords or addresses), so it can be fixed.
    echo json_encode($ok ? ['ok' => true] : ['ok' => false, 'error' => $GLOBALS['dfq_mail_error'] ?? null]);
    exit;
}
function clean($v, $max) {
    $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v);
    return mb_substr(trim((string)$v), 0, $max, 'UTF-8');
}
function enc($s) { return '=?UTF-8?B?' . base64_encode($s) . '?='; }

/* ---------------- Sending ---------------- */

function smtp_password() {
    $homes = [getenv('HOME') ?: '', dirname(__DIR__, 4)];   // .../domains/<site>/public_html/quiz → home
    foreach ($homes as $h) {
        $f = rtrim($h, '/') . '/' . SMTP_PASSWORD_FILE;
        if ($h !== '' && @is_readable($f)) {
            $p = trim((string)@file_get_contents($f));
            if ($p !== '') return $p;
        }
    }
    return null;
}

// Writes all of $data. One fwrite() on an SSL socket can send only part of a big email
// (the certificate PDF is ~1 MB), which left the server waiting and the email unsent.
function write_all($fp, $data) {
    for ($off = 0, $len = strlen($data), $stalls = 0; $off < $len; ) {
        $n = @fwrite($fp, substr($data, $off, 65536));
        if ($n === false) return false;
        if ($n === 0) { if (++$stalls > 50) return false; usleep(100000); continue; }
        $off += $n; $stalls = 0;
    }
    return true;
}

// Minimal SMTP client (implicit TLS on port 465, AUTH LOGIN). Returns true when the server accepted the message.
function smtp_send($to, $replyTo, $subject, $extraHeaders, $body, $password) {
    $fp = @stream_socket_client('ssl://' . SMTP_HOST . ':' . SMTP_PORT, $errno, $errstr, 20);
    if (!$fp) { error_log("digifox quiz: SMTP connect failed: $errstr"); $GLOBALS['dfq_mail_error'] = 'smtp connect'; return false; }
    stream_set_timeout($fp, 60);
    $read = function () use ($fp) {
        $resp = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;   // last line of a (multi-line) reply
        }
        return $resp;
    };
    // $label is what goes in the error log, so the login steps are never logged.
    $cmd = function ($line, $expect, $label = null) use ($fp, $read) {
        if ($line !== null && !write_all($fp, $line . "\r\n")) { $GLOBALS['dfq_mail_error'] = 'smtp write'; return false; }
        $resp = $read();
        if ((int)substr($resp, 0, 3) !== $expect) {
            error_log('digifox quiz: SMTP ' . ($label ?? $line ?? 'reply') . ' -> ' . trim($resp));
            $GLOBALS['dfq_mail_error'] = 'smtp ' . ($label ?? strtok((string)$line, ' :')) . ' ' . substr(trim($resp), 0, 3);
            return false;
        }
        return true;
    };
    $domain = substr(strrchr(FROM_EMAIL, '@'), 1);
    $ok = $cmd(null, 220, 'greeting')
       && $cmd('EHLO ' . $domain, 250)
       && $cmd('AUTH LOGIN', 334)
       && $cmd(base64_encode(SMTP_USER), 334, 'login (user)')
       && $cmd(base64_encode($password), 235, 'login (password)')
       && $cmd('MAIL FROM:<' . FROM_EMAIL . '>', 250)
       && $cmd('RCPT TO:<' . $to . '>', 250)
       && $cmd('DATA', 354);
    if ($ok) {
        $msg = 'Date: ' . date('r') . "\r\n"
             . 'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . ">\r\n"
             . 'From: ' . enc(FROM_NAME) . ' <' . FROM_EMAIL . ">\r\n"
             . "To: <$to>\r\n"
             . "Reply-To: <$replyTo>\r\n"
             . "Subject: $subject\r\n"
             . $extraHeaders . "\r\n\r\n"
             . $body;
        $msg = preg_replace('/(?<!\r)\n/', "\r\n", $msg);
        $msg = preg_replace('/^\./m', '..', $msg);              // dot-stuffing
        $ok = write_all($fp, rtrim($msg, "\r\n") . "\r\n.\r\n");
        if (!$ok) $GLOBALS['dfq_mail_error'] = 'smtp write';
        $ok = $ok && $cmd(null, 250, 'end of message');
    }
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return $ok;
}

// $extraHeaders: MIME headers only (MIME-Version, Content-Type, ...), lines joined with \r\n.
function send_mail($to, $replyTo, $subject, $extraHeaders, $body) {
    $subject = enc($subject);
    $password = smtp_password();
    $GLOBALS['dfq_mail_error'] = $password === null ? 'smtp password file missing' : null;
    // Try SMTP twice (a busy mail server can refuse one connection), then the server's own mail()
    // so the email still goes out (unsigned mail() may land in spam, so it is only the backup).
    for ($try = 0; $password !== null && $try < 2; $try++) {
        if (smtp_send($to, $replyTo, $subject, $extraHeaders, $body, $password)) return true;
        if ($try === 0) sleep(2);
    }
    error_log('digifox quiz: sending with mail() instead of SMTP (' . ($GLOBALS['dfq_mail_error'] ?? '?') . ')');
    $headers = 'From: ' . enc(FROM_NAME) . ' <' . FROM_EMAIL . ">\r\nReply-To: $replyTo\r\n" . $extraHeaders;
    if (@mail($to, $subject, $body, $headers, '-f' . FROM_EMAIL)) return true;
    $GLOBALS['dfq_mail_error'] = trim(($GLOBALS['dfq_mail_error'] ?? '') . '; mail() failed', '; ');
    return false;
}

// A text/plain part plus one attachment.
function with_attachment($text, $mime, $filename, $data) {
    $b = 'dfq_' . bin2hex(random_bytes(12));
    $headers = "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$b\"";
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($text))
          . "--$b\r\nContent-Type: $mime; name=\"$filename\"\r\n"
          . "Content-Transfer-Encoding: base64\r\n"
          . "Content-Disposition: attachment; filename=\"$filename\"\r\n\r\n"
          . chunk_split(base64_encode($data))
          . "--$b--\r\n";
    return [$headers, $body];
}

/* ---------------- Request ---------------- */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(false, 405);

// Only accept requests that come from the quiz page on your own site.
$src  = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
$host = strtolower((string)parse_url($src, PHP_URL_HOST));
if (!in_array($host, ALLOWED_HOSTS, true)) out(false, 403);

$in = json_decode((string)file_get_contents('php://input', false, null, 0, 6000000), true);
if (!is_array($in)) out(false, 400);

$type  = (string)($in['type'] ?? '');
$name  = clean($in['name'] ?? '', 80);
$email = clean($in['email'] ?? '', 120);
$phone = clean($in['phone'] ?? '', 20);
$loc   = clean($in['location'] ?? '', 80);

if ($name === '' || $loc === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^\+?[0-9 \-]{7,20}$/', $phone)) out(false, 422);

$plain = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64";

// 1. Notice to Digifox when someone starts the test.
if ($type === 'start') {
    $body = "A participant has started the Digifox Quiz.\r\n\r\n"
          . "Name: $name\r\nEmail: $email\r\nPhone: $phone\r\nLocation: $loc\r\n"
          . 'Started: ' . date('d M Y, h:i A') . " IST\r\n";
    out(send_mail(ADMIN_EMAIL, $email, "Digifox Quiz: $name has started the test", $plain, chunk_split(base64_encode($body))));
}

// 2. Notice to Digifox with the participant's Google review screenshot (sent when they add it).
if ($type === 'review') {
    $score = (int)($in['score'] ?? 0);
    if ($score < PASS_MARK || $score > TOTAL) out(false, 422);

    $img = base64_decode((string)($in['image'] ?? ''), true);
    if ($img === false || strlen($img) > 1500000 || strncmp($img, "\xFF\xD8\xFF", 3) !== 0) out(false, 422);

    $text = "A participant has added their Google review screenshot (attached) and has been sent their certificate.\r\n\r\n"
          . "Name: $name\r\nEmail: $email\r\nPhone: $phone\r\nLocation: $loc\r\n"
          . "Score: $score / " . TOTAL . "\r\n"
          . 'Added: ' . date('d M Y, h:i A') . " IST\r\n\r\n"
          . "Google reviews: https://g.page/r/CY-wzdsLShK7EAE/review\r\n";
    $file = 'Review-screenshot-' . (preg_replace('/[^A-Za-z0-9]+/', '-', $name) ?: 'participant') . '.jpg';
    [$headers, $body] = with_attachment($text, 'image/jpeg', $file, $img);
    out(send_mail(ADMIN_EMAIL, $email, "Digifox Quiz: review screenshot from $name", $headers, $body));
}

// 3. Certificate email to the participant (score of 12 or more).
if ($type === 'certificate') {
    $score = (int)($in['score'] ?? 0);
    if ($score < PASS_MARK || $score > TOTAL) out(false, 422);

    $pdf = base64_decode((string)($in['pdf'] ?? ''), true);
    if ($pdf === false || strlen($pdf) > 4000000 || strncmp($pdf, '%PDF-', 5) !== 0) { $GLOBALS['dfq_mail_error'] = 'pdf missing or too big'; out(false, 422); }

    $text = <<<TXT
Hello {$name},

Congratulations on completing the Digifox Quiz. Your certificate of completion is attached to this email as a PDF.

Thank you for taking part. As a quiz participant you are welcome to attend our demo classes at no charge.

Demo class details
- Day: every Sunday
- Time: 5:00 PM to 6:00 PM
- Fee: none

The classes cover digital marketing basics and practical ways to build digital skills for a career, freelancing or a business. If you would like to join, you can find more details on our website: https://digifoxprosolutions.com/

If you have any questions, just reply to this email.

Best regards,
Team Digifox Pro Solutions
https://digifoxprosolutions.com/
TXT;
    $text = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $text);

    [$headers, $body] = with_attachment($text, 'application/pdf', 'Digifox-Quiz-Certificate.pdf', $pdf);
    $sent = send_mail($email, FROM_EMAIL, 'Your Digifox Quiz Certificate', $headers, $body);
    if (!$sent) {
        // Tell Digifox, with the certificate attached, so it can be forwarded to the participant by hand.
        $why = $GLOBALS['dfq_mail_error'] ?? 'unknown';
        $note = "The certificate email to $name <$email> could not be sent ($why).\r\n"
              . "Their certificate is attached: please forward it to them.\r\n\r\n"
              . "Phone: $phone\r\nLocation: $loc\r\nScore: $score / " . TOTAL . "\r\n";
        [$h2, $b2] = with_attachment($note, 'application/pdf', 'Digifox-Quiz-Certificate.pdf', $pdf);
        send_mail(ADMIN_EMAIL, $email, "Digifox Quiz: certificate NOT delivered to $name", $h2, $b2);
        $GLOBALS['dfq_mail_error'] = $why;
    }
    out($sent);
}

out(false, 400);
