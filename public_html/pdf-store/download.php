<?php
// Digifox PDF Store: sends the bought file for a valid download link (download.php?t=...).
// Links are signed and expire after LINK_DAYS days (see lib.php). The files live outside
// public_html, in ~/pdf-store-files/, so they cannot be opened without a link.
require __DIR__ . '/lib.php';

function fail($msg, $code) {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
       . '<title>Download</title><body style="font-family:Roboto,Arial,sans-serif;max-width:520px;margin:60px auto;padding:0 20px;line-height:1.6">'
       . '<h2>' . htmlspecialchars($msg) . '</h2><p>Need help? Message us on <a href="https://wa.me/916282415200">WhatsApp (+91 62824 15200)</a> '
       . 'or reply to your order email, and we will send it again.</p><p><a href="./">Back to the PDF Store</a></p></body>';
    exit;
}

$t = read_token($_GET['t'] ?? '');
if (!$t) fail('This download link is not valid or has expired.', 403);
$rec = order_record($t['order']);
if (empty($rec['paid_at']) || ($rec['product'] ?? '') !== $t['product']) fail('We could not find this order.', 404);

$path = product_path(PRODUCTS[$t['product']]['file']);
if (!is_file($path)) {
    error_log('digifox pdf-store: missing file ' . $path);
    fail('This file is being updated. Please try again in a little while.', 503);
}
order_record($t['order'], ['downloads' => (int)($rec['downloads'] ?? 0) + 1, 'last_download' => date('c')]);

$name = basename($path);
header('Content-Type: ' . (substr($name, -4) === '.zip' ? 'application/zip' : 'application/pdf'));
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex');
readfile($path);
