<?php
// Digifox PDF Store: serves the preview image of one of the first pages of a PDF (preview.php?p=<product>&n=1).
// The images are made on setup.php and kept outside public_html in ~/pdf-store-previews/.
require __DIR__ . '/lib.php';

$id = (string)($_GET['p'] ?? '');
$n  = (int)($_GET['n'] ?? 0);
$f  = isset(PRODUCTS[$id]) && $n >= 1 && $n <= PREVIEW_PAGES ? preview_path($id, $n) : '';
if ($f === '' || !is_file($f)) { http_response_code(404); header('Cache-Control: no-store'); exit; }

header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($f));
header('X-Content-Type-Options: nosniff');
// The page asks with ?v=<time the image was made>, so a new image gets a new address.
header('Cache-Control: public, max-age=' . (isset($_GET['v']) ? 2592000 : 300));
readfile($f);
