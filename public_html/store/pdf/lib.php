<?php
// Digifox PDF Store: shared code for api.php, download.php and webhook.php.
// Opening this file in a browser does nothing.
//
// Nothing secret is in this folder or in the repository. On the server, in the hosting
// account's home folder (outside public_html):
//   ~/.digifox-razorpay       line 1: Razorpay Key ID, line 2: Key Secret, line 3 (optional): webhook secret
//                             (written by the "Publish website" GitHub Action from repository secrets)
//   ~/.digifox-smtp-password  the info@ mailbox password (already used by the quiz)
//   ~/.digifox-store-secret   random key that signs download links (created automatically)
//   ~/.digifox-meta-capi      Meta Conversions API token (+ optional test event code), saved on setup.php
//   ~/pdf-store-files/        the PDF files to sell (upload them on setup.php, or with hPanel File Manager)
//   ~/pdf-store-orders/       a record of each paid order (created automatically)
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

/* ------------------------------------------------------------------
 * THE CATALOGUE. Prices here are what customers are charged; the page
 * reads them from here too, so change a price only in this list.
 * 'file' is the file name inside ~/pdf-store-files/ on the server.
 * ------------------------------------------------------------------ */
const PRODUCTS = [
    'formula-book'        => ['title' => 'Performance Marketing Formula Book',              'price' => 59,  'file' => 'performance-marketing-formula-book.pdf'],
    'geo-aeo'             => ['title' => 'DigiFox GEO & AEO Playbook',                      'price' => 29,  'file' => 'geo-aeo-playbook.pdf'],
    'seo-audit'           => ['title' => 'DigiFox SEO Audit Workbook',                      'price' => 49,  'file' => 'seo-audit-workbook.pdf'],
    'competitor-workbook' => ['title' => 'Competitor Research & Analysis Master Workbook', 'price' => 49,  'file' => 'competitor-research-workbook.pdf'],
    'interview-guide'     => ['title' => 'Digital Marketing Interview Preparation Guide',  'price' => 29,  'file' => 'interview-preparation-guide.pdf'],
    'tool-vault'          => ['title' => "The Digital Marketer's Tool Vault",               'price' => 59,  'file' => 'digital-marketers-tool-vault.pdf'],
    'claude-prompts'      => ['title' => "Digital Marketer's AI Prompt Vault",              'price' => 49,  'file' => 'ai-prompt-vault-100-claude-prompts.pdf'],
    'ai-seo-prompts'      => ['title' => 'AI SEO Master Prompt Kit',                        'price' => 49,  'file' => 'ai-seo-master-prompt-kit.pdf'],
    'seo-terms'           => ['title' => '50 Advanced SEO Terms',                           'price' => 29,  'file' => '50-advanced-seo-terms.pdf'],
    // The bundle is built automatically as a ZIP of all the PDFs above (see product_file()).
    'starter-kit'         => ['title' => 'Digital Marketing Starter Kit (all 9 PDFs)',     'price' => 199, 'file' => 'digifox-complete-pdf-bundle.zip', 'bundle' => true],
];

const ADMIN_EMAIL   = 'info@digifoxprosolutions.com';   // gets a notice for every sale
const FROM_EMAIL    = 'info@digifoxprosolutions.com';
const FROM_NAME     = 'Digifox Pro Solutions';
const SITE          = 'https://digifoxprosolutions.com';
const ALLOWED_HOSTS = ['digifoxprosolutions.com', 'www.digifoxprosolutions.com'];
const LINK_DAYS     = 7;                         // how long a download link works
const MAX_ATTACH    = 7000000;                   // attach the file to the email when it is smaller than this (bytes)

// Meta Conversions API: purchases are also sent from the server (deduplicated with the browser pixel).
// The access token is saved on setup.php into ~/.digifox-meta-capi (line 1 token, line 2 optional test event code).
const META_PIXEL_ID = '2137139433844948';
const GRAPH_VERSION = 'v26.0';   // released July 2026; update when Meta retires it

const SMTP_HOST = 'smtp.hostinger.com';
const SMTP_PORT = 465;
const SMTP_USER = 'info@digifoxprosolutions.com';

date_default_timezone_set('Asia/Kolkata');

/* ---------------- Files in the home folder ---------------- */

// The hosting account's home folder: the first candidate that holds one of our settings files,
// else the folder five levels up (.../domains/<site>/public_html/store/pdf → home).
function home_dir() {
    static $home = null;
    if ($home !== null) return $home;
    // Every folder above public_html (nearest first; never public_html itself, which is on the web), then whatever PHP reports as HOME.
    $cands = [];
    for ($d = dirname(__DIR__, 3); $d !== '' && $d !== '/' && $d !== '.'; $d = dirname($d)) {
        $cands[] = $d;
        if (dirname($d) === $d) break;
    }
    foreach ([getenv('HOME'), $_SERVER['HOME'] ?? '', dirname(__DIR__, 5)] as $h) if ((string)$h !== '') $cands[] = rtrim((string)$h, '/');
    $cands = array_values(array_unique($cands));
    foreach ($cands as $h) {
        foreach (['.digifox-razorpay', '.digifox-smtp-password', '.digifox-store-secret'] as $f) {
            if (@is_file("$h/$f")) return $home = $h;
        }
    }
    return $home = dirname(__DIR__, 5);
}
// Why payments are off, for the setup check (never shows a key or a path).
function razorpay_status() {
    $f = home_dir() . '/.digifox-razorpay';
    if (!@file_exists($f)) return @is_file(home_dir() . '/.digifox-smtp-password')
        ? 'key file not found next to .digifox-smtp-password (check the exact name .digifox-razorpay)'
        : 'key file not found, and .digifox-smtp-password was not found either in any folder above the website';
    if (!@is_readable($f)) return 'key file cannot be read (permissions)';
    $l = array_map('trim', preg_split('/\R/', (string)home_file('.digifox-razorpay')));
    if (count($l) < 2 || $l[0] === '' || ($l[1] ?? '') === '') return 'key file needs the Key ID on line 1 and the Key Secret on line 2';
    if (!preg_match('/^rzp_(test|live)_\w+$/', $l[0])) return 'line 1 is not a Razorpay Key ID (rzp_test_... or rzp_live_...)';
    return 'ok';
}
function home_file($name) {
    $f = home_dir() . '/' . $name;
    return @is_readable($f) ? trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)@file_get_contents($f))) : null;
}
function razorpay_keys() {
    $raw = home_file('.digifox-razorpay');
    if ($raw === null) return null;
    $l = array_map('trim', preg_split('/\R/', $raw));
    if (!preg_match('/^rzp_(test|live)_\w+$/', $l[0] ?? '') || ($l[1] ?? '') === '') return null;
    return ['id' => $l[0], 'secret' => $l[1], 'webhook' => $l[2] ?? ''];
}
function store_secret() {
    $f = home_dir() . '/.digifox-store-secret';
    $s = @is_readable($f) ? trim((string)file_get_contents($f)) : '';
    if (strlen($s) < 32) {
        $s = bin2hex(random_bytes(32));
        $old = umask(077);
        file_put_contents($f, $s, LOCK_EX);
        umask($old);
    }
    return $s;
}
function product_path($file) {
    return home_dir() . '/pdf-store-files/' . basename($file);
}
// The file to deliver for a product, or null when it is not on the server yet.
// The bundle is a ZIP of every single PDF, rebuilt whenever one of them changes.
function product_file($id) {
    $p = PRODUCTS[$id] ?? null;
    if (!$p) return null;
    if (empty($p['bundle'])) { $f = product_path($p['file']); return is_file($f) ? $f : null; }
    $parts = []; $stamp = '';
    foreach (PRODUCTS as $pid => $q) {
        if (!empty($q['bundle'])) continue;
        $f = product_path($q['file']);
        if (!is_file($f)) { error_log("digifox pdf-store: bundle is missing {$q['file']}"); return null; }
        $parts[] = $f; $stamp .= $q['file'] . filesize($f) . filemtime($f);
    }
    $zip = product_path($p['file']);
    $mark = $zip . '.built';
    if (is_file($zip) && @file_get_contents($mark) === md5($stamp)) return $zip;
    if (!class_exists('ZipArchive')) { error_log('digifox pdf-store: ZipArchive is not available to build the bundle'); return null; }
    $tmp = $zip . '.tmp';
    @unlink($tmp);
    $z = new ZipArchive();
    if ($z->open($tmp, ZipArchive::CREATE) !== true) return null;
    foreach ($parts as $f) $z->addFile($f, basename($f));
    if (!$z->close() || !rename($tmp, $zip)) { @unlink($tmp); return null; }
    file_put_contents($mark, md5($stamp));
    return $zip;
}
// Images of a PDF's first pages, shown on the store page. Made on setup.php from the uploaded PDFs.
const PREVIEW_PAGES = 2;
function preview_path($id, $n) {
    return home_dir() . '/pdf-store-previews/' . preg_replace('/[^a-z0-9-]/', '', $id) . '-' . (int)$n . '.jpg';
}
// Web addresses of a product's preview pages (empty until all of them exist). ?v= changes when a page is remade.
function preview_urls($id) {
    $urls = [];
    for ($n = 1; $n <= PREVIEW_PAGES; $n++) {
        $f = preview_path($id, $n);
        if (!is_file($f)) return [];
        $urls[] = 'preview.php?p=' . rawurlencode($id) . '&n=' . $n . '&v=' . filemtime($f);
    }
    return $urls;
}
function orders_dir() {
    $d = home_dir() . '/pdf-store-orders';
    if (!is_dir($d)) { @mkdir($d, 0700, true); }
    return $d;
}
// One JSON file per order: what was bought, by whom, and whether the email went out.
function order_record($orderId, $merge = null) {
    $f = orders_dir() . '/' . preg_replace('/[^A-Za-z0-9_]/', '', $orderId) . '.json';
    $rec = @is_readable($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    if ($merge !== null) {
        $rec = array_merge($rec, $merge);
        file_put_contents($f, json_encode($rec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    return $rec;
}

/* ---------------- Small helpers ---------------- */

function json_out($data, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function clean($v, $max) {
    $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$v);
    return mb_substr(trim((string)$v), 0, $max, 'UTF-8');
}
function enc($s) { return '=?UTF-8?B?' . base64_encode($s) . '?='; }
function b64url($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function from_own_site() {
    $src = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
    return in_array(strtolower((string)parse_url($src, PHP_URL_HOST)), ALLOWED_HOSTS, true);
}

/* ---------------- Download links ---------------- */

// A link is "<order>.<product>.<expiry>.<signature>"; it works until the expiry for that one product.
function make_token($orderId, $productId, $days = LINK_DAYS) {
    $payload = $orderId . '.' . $productId . '.' . (time() + $days * 86400);
    return $payload . '.' . b64url(hash_hmac('sha256', $payload, store_secret(), true));
}
function read_token($t) {
    $p = explode('.', (string)$t);
    if (count($p) !== 4) return null;
    [$orderId, $productId, $exp, $sig] = $p;
    $good = b64url(hash_hmac('sha256', "$orderId.$productId.$exp", store_secret(), true));
    if (!hash_equals($good, $sig) || !isset(PRODUCTS[$productId]) || (int)$exp < time()) return null;
    return ['order' => $orderId, 'product' => $productId, 'exp' => (int)$exp];
}
function download_url($token) { return SITE . '/store/pdf/download.php?t=' . rawurlencode($token); }

/* ---------------- Razorpay ---------------- */

function razorpay($method, $path, $body = null) {
    $k = razorpay_keys();
    if (!$k) return null;
    $ch = curl_init('https://api.razorpay.com/v1/' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $k['id'] . ':' . $k['secret'],
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $res  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode((string)$res, true);
    if ($code < 200 || $code >= 300 || !is_array($data)) {
        error_log("digifox pdf-store: Razorpay $method $path -> $code " . substr((string)$res, 0, 300));
        return null;
    }
    return $data;
}

/* ---------------- Meta Conversions API ---------------- */

function meta_capi_settings() {
    $raw = home_file('.digifox-meta-capi');
    if (!$raw) return null;
    $l = array_map('trim', preg_split('/\R/', $raw));
    return $l[0] !== '' ? ['token' => $l[0], 'test' => $l[1] ?? ''] : null;
}
function meta_graph($method, $path, $params) {
    $url = 'https://graph.facebook.com/' . GRAPH_VERSION . '/' . $path;
    $ch = curl_init($method === 'GET' ? $url . '?' . http_build_query($params) : $url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
    if ($method === 'POST') curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode((string)$res, true) ?: []];
}
function sha($v) { return hash('sha256', $v); }
// The Purchase event for a paid order. event_id matches the browser pixel's eventID, so Meta counts the sale once.
function meta_purchase_event($rec) {
    $p = PRODUCTS[$rec['product']];
    $user = ['country' => [sha('in')]];
    $email = strtolower(trim($rec['email'] ?? ''));
    if ($email !== '') $user['em'] = [sha($email)];
    $ph = preg_replace('/\D/', '', $rec['phone'] ?? '');
    if (strlen($ph) === 11 && $ph[0] === '0') $ph = substr($ph, 1);
    if (strlen($ph) === 10) $ph = '91' . $ph;
    if ($ph !== '') $user['ph'] = [sha($ph)];
    $parts = preg_split('/\s+/', mb_strtolower(trim($rec['name'] ?? ''), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
    if ($parts) { $user['fn'] = [sha($parts[0])]; if (count($parts) > 1) $user['ln'] = [sha(end($parts))]; }
    foreach (['client_ip' => 'client_ip_address', 'user_agent' => 'client_user_agent', 'fbp' => 'fbp', 'fbc' => 'fbc'] as $k => $m) {
        if (!empty($rec[$k])) $user[$m] = $rec[$k];
    }
    return [
        'event_name'       => 'Purchase',
        'event_time'       => strtotime($rec['paid_at'] ?? 'now') ?: time(),
        'event_id'         => 'purchase-' . $rec['order_id'],
        'action_source'    => 'website',
        'event_source_url' => SITE . '/store/pdf/',
        'user_data'        => $user,
        'custom_data'      => ['currency' => 'INR', 'value' => (float)$rec['amount'], 'content_ids' => [$rec['product']],
                               'content_name' => $p['title'], 'content_type' => 'product', 'order_id' => $rec['order_id']],
    ];
}
// Sends the Purchase once per order. Skipped when not set up or when the buyer declined cookies.
function meta_send_purchase($rec) {
    if (!empty($rec['capi_at']) || ($rec['consent'] ?? '') === 'denied') return $rec;
    $cfg = meta_capi_settings();
    if (!$cfg) return $rec;
    $params = ['data' => json_encode([meta_purchase_event($rec)]), 'access_token' => $cfg['token']];
    if ($cfg['test'] !== '') $params['test_event_code'] = $cfg['test'];
    [$code, $res] = meta_graph('POST', META_PIXEL_ID . '/events', $params);
    if ($code === 200 && !empty($res['events_received'])) return order_record($rec['order_id'], ['capi_at' => date('c'), 'capi_error' => null]);
    $msg = $res['error']['message'] ?? "HTTP $code";
    error_log('digifox pdf-store: Conversions API -> ' . substr($msg, 0, 200));
    return order_record($rec['order_id'], ['capi_error' => substr($msg, 0, 200)]);
}

/* ---------------- Email (Hostinger SMTP, same as the quiz) ---------------- */

function smtp_send($to, $replyTo, $subject, $extraHeaders, $body, $password) {
    $fp = @stream_socket_client('ssl://' . SMTP_HOST . ':' . SMTP_PORT, $errno, $errstr, 20);
    if (!$fp) { error_log("digifox pdf-store: SMTP connect failed: $errstr"); $GLOBALS['dfp_mail_error'] = 'could not connect to the mail server'; return false; }
    stream_set_timeout($fp, 60);
    $read = function () use ($fp) {
        $resp = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $resp;
    };
    $cmd = function ($line, $expect, $label = null) use ($fp, $read) {
        if ($line !== null) fwrite($fp, $line . "\r\n");
        $resp = $read();
        if ((int)substr($resp, 0, 3) !== $expect) {
            error_log('digifox pdf-store: SMTP ' . ($label ?? $line ?? 'reply') . ' -> ' . trim($resp));
            $what = $label ?? strtok((string)$line, ' :');
            $GLOBALS['dfp_mail_error'] = 'the mail server refused the ' . (strpos($what, 'login') === 0 ? 'info@ mailbox password (SMTP login)' : $what . ' step')
                                       . ' (' . substr(trim($resp), 0, 3) . ')';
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
        $msg = preg_replace('/^\./m', '..', $msg);
        // Write in pieces: one fwrite() on an SSL socket can send only part of a big email (attachments).
        $data = rtrim($msg, "\r\n") . "\r\n.\r\n";
        for ($off = 0, $stalls = 0; $off < strlen($data) && $stalls < 50; ) {
            $n = @fwrite($fp, substr($data, $off, 65536));
            if ($n === false) break;
            if ($n === 0) { $stalls++; usleep(100000); continue; }
            $off += $n; $stalls = 0;
        }
        $ok = $cmd(null, 250, 'end of message');
    }
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return $ok;
}
function send_mail($to, $replyTo, $subject, $extraHeaders, $body) {
    $subject = enc($subject);
    $password = home_file('.digifox-smtp-password');
    $GLOBALS['dfp_mail_error'] = $password ? null : 'the info@ mailbox password file is missing';
    if ($password && smtp_send($to, $replyTo, $subject, $extraHeaders, $body, $password)) return true;
    // SMTP is missing or failed: try the server's own mail() so the email still goes out (it may land in spam).
    error_log('digifox pdf-store: sending with mail() instead of SMTP (likely to be marked as spam)');
    $headers = 'From: ' . enc(FROM_NAME) . ' <' . FROM_EMAIL . ">\r\nReply-To: $replyTo\r\n" . $extraHeaders;
    if (@mail($to, $subject, $body, $headers, '-f' . FROM_EMAIL)) return true;
    $GLOBALS['dfp_mail_error'] = trim(($GLOBALS['dfp_mail_error'] ?? 'SMTP failed') . '; the backup mail() also failed', '; ');
    return false;
}
// Plain text, with the file attached when $path is given.
function send_text($to, $subject, $text, $path = null, $replyTo = FROM_EMAIL) {
    $text = str_replace(["\r\n", "\n"], ["\n", "\r\n"], $text);
    if ($path === null) {
        return send_mail($to, $replyTo, $subject,
            "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64",
            chunk_split(base64_encode($text)));
    }
    $name = basename($path);
    $mime = substr($name, -4) === '.zip' ? 'application/zip' : 'application/pdf';
    $b = 'dfs_' . bin2hex(random_bytes(12));
    $body = "--$b\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
          . chunk_split(base64_encode($text))
          . "--$b\r\nContent-Type: $mime; name=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n"
          . "Content-Disposition: attachment; filename=\"$name\"\r\n\r\n"
          . chunk_split(base64_encode((string)file_get_contents($path)))
          . "--$b--\r\n";
    return send_mail($to, $replyTo, $subject, "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"$b\"", $body);
}

// The customer's "here is your PDF" email: always the download link, plus the file when it is small enough.
function email_purchase($rec) {
    $p     = PRODUCTS[$rec['product']];
    $token = make_token($rec['order_id'], $rec['product']);
    $path  = product_file($rec['product']);
    $attach = ($path && filesize($path) <= MAX_ATTACH) ? $path : null;
    $until = date('d M Y', time() + LINK_DAYS * 86400);
    $name  = $rec['name'] !== '' ? $rec['name'] : 'there';
    $text = "Hello {$name},\n\n"
          . "Thank you for buying \"{$p['title']}\" from Digifox Pro Solutions.\n\n"
          . ($attach ? "Your file is attached to this email. You can also download it here until $until:\n"
                     : "Download your file here (the link works until $until):\n")
          . download_url($token) . "\n\n"
          . "Order: {$rec['order_id']}\nPayment: {$rec['payment_id']}\nAmount paid: Rs. {$rec['amount']}\n\n"
          . "The file is for your personal use only. If you have any problem, just reply to this email or message us on WhatsApp: +91 62824 15200.\n\n"
          . "Want to learn more? Join our free live demo class every Sunday, 5:00 PM to 6:00 PM.\n\n"
          . "Best regards,\nTeam Digifox Pro Solutions\n" . SITE . "/\n";
    return send_text($rec['email'], 'Your PDF: ' . $p['title'], $text, $attach);
}

function email_admin_sale($rec) {
    $p = PRODUCTS[$rec['product']];
    $text = "New PDF Store sale.\n\n"
          . "Product: {$p['title']}\nAmount: Rs. {$rec['amount']}\n"
          . "Name: {$rec['name']}\nEmail: {$rec['email']}\nPhone: {$rec['phone']}\n"
          . "Order: {$rec['order_id']}\nPayment: {$rec['payment_id']}\n"
          . 'Time: ' . date('d M Y, h:i A') . " IST\n";
    return send_text(ADMIN_EMAIL, "PDF Store sale: {$p['title']} (Rs. {$rec['amount']})", $text, null, $rec['email'] ?: FROM_EMAIL);
}

// Marks a Razorpay order as paid (once): records it, notifies info@, and emails the customer if they asked.
// Called from api.php (after the checkout) and webhook.php (in case the customer closed the page).
function complete_order($order, $paymentId, $forceEmail = false) {
    $productId = (string)($order['notes']['product'] ?? '');
    if (!isset(PRODUCTS[$productId])) return null;
    if ((int)$order['amount'] !== PRODUCTS[$productId]['price'] * 100) {
        error_log('digifox pdf-store: amount mismatch for order ' . $order['id']);
        return null;
    }
    $rec = order_record($order['id']);
    $first = empty($rec['paid_at']);
    if ($first) {
        $rec = order_record($order['id'], [
            'order_id'   => $order['id'],
            'payment_id' => $paymentId,
            'product'    => $productId,
            'amount'     => PRODUCTS[$productId]['price'],
            'name'       => (string)($order['notes']['name'] ?? ''),
            'email'      => (string)($order['notes']['email'] ?? ''),
            'phone'      => (string)($order['notes']['phone'] ?? ''),
            'wants_email'=> ($order['notes']['send_email'] ?? '') === 'yes',
            'paid_at'    => date('c'),
        ]);
        email_admin_sale($rec);
    }
    $rec = meta_send_purchase($rec);
    if (($rec['wants_email'] || $forceEmail) && empty($rec['emailed_at']) && filter_var($rec['email'], FILTER_VALIDATE_EMAIL)) {
        if (email_purchase($rec)) $rec = order_record($order['id'], ['emailed_at' => date('c')]);
    }
    return $rec;
}
