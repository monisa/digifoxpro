<?php
// Digifox PDF Store: what the store page (index.html) talks to.
//   GET  api.php?a=catalog   prices and whether payments are switched on
//   POST {a:"order", product, name, email, phone, send_email}   creates a Razorpay order
//   POST {a:"verify", order_id, payment_id, signature}         checks the payment, returns the download link
//   POST {a:"email", token}                                    emails the file for a paid order
//   POST {a:"sample", email}                                   emails the free sample
require __DIR__ . '/lib.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    if (($_GET['a'] ?? '') !== 'catalog') json_out(['ok' => false], 400);
    $k = razorpay_keys();
    $list = [];
    foreach (PRODUCTS as $id => $p) $list[$id] = ['title' => $p['title'], 'price' => $p['price']];
    json_out(['ok' => true, 'products' => $list, 'payments' => (bool)$k, 'setup' => razorpay_status(),
              'test_mode' => $k ? strpos($k['id'], 'rzp_test_') === 0 : false]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_out(['ok' => false], 405);
if (!from_own_site()) json_out(['ok' => false], 403);
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 20000), true);
if (!is_array($in)) json_out(['ok' => false], 400);
$a = (string)($in['a'] ?? '');

/* 1. Start a checkout: the price always comes from PRODUCTS, never from the page. */
if ($a === 'order') {
    $productId = (string)($in['product'] ?? '');
    $name  = clean($in['name'] ?? '', 80);
    $email = clean($in['email'] ?? '', 120);
    $phone = clean($in['phone'] ?? '', 20);
    if (!isset(PRODUCTS[$productId])) json_out(['ok' => false, 'error' => 'Unknown product.'], 422);
    if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^\+?[0-9 \-]{7,20}$/', $phone))
        json_out(['ok' => false, 'error' => 'Please enter your name, a valid email and phone number.'], 422);
    $k = razorpay_keys();
    if (!$k) json_out(['ok' => false, 'error' => 'Online payment is being set up. Please message us on WhatsApp to buy this PDF.'], 503);

    $p = PRODUCTS[$productId];
    $order = razorpay('POST', 'orders', [
        'amount'   => $p['price'] * 100,            // in paise
        'currency' => 'INR',
        'receipt'  => 'pdf-' . substr(bin2hex(random_bytes(6)), 0, 12),
        'notes'    => ['product' => $productId, 'name' => $name, 'email' => $email, 'phone' => $phone,
                       'send_email' => empty($in['send_email']) ? 'no' : 'yes'],
    ]);
    if (!$order || empty($order['id'])) json_out(['ok' => false, 'error' => 'Could not start the payment. Please try again.'], 502);
    json_out(['ok' => true, 'key' => $k['id'], 'order_id' => $order['id'], 'amount' => $order['amount'],
              'title' => $p['title'], 'name' => $name, 'email' => $email, 'phone' => $phone]);
}

/* 2. After Razorpay's popup says "paid": check its signature, then hand out the link. */
if ($a === 'verify') {
    $orderId   = (string)($in['order_id'] ?? '');
    $paymentId = (string)($in['payment_id'] ?? '');
    $signature = (string)($in['signature'] ?? '');
    $k = razorpay_keys();
    if (!$k || !preg_match('/^order_\w+$/', $orderId) || !preg_match('/^pay_\w+$/', $paymentId)) json_out(['ok' => false], 422);
    if (!hash_equals(hash_hmac('sha256', "$orderId|$paymentId", $k['secret']), $signature)) json_out(['ok' => false, 'error' => 'Payment could not be verified.'], 403);

    $order = razorpay('GET', 'orders/' . $orderId);
    if (!$order) json_out(['ok' => false, 'error' => 'Payment received but we could not confirm it yet. Please message us on WhatsApp with your payment ID: ' . $paymentId], 502);
    $rec = complete_order($order, $paymentId);
    if (!$rec) json_out(['ok' => false, 'error' => 'Please message us on WhatsApp with your payment ID: ' . $paymentId], 422);

    $token = make_token($orderId, $rec['product']);
    json_out(['ok' => true, 'token' => $token, 'download' => download_url($token),
              'title' => PRODUCTS[$rec['product']]['title'], 'amount' => $rec['amount'], 'email' => $rec['email'],
              'emailed' => !empty($rec['emailed_at'])]);
}

/* 3. "Send it to my email" on the success screen (only for a paid order, at most 3 times). */
if ($a === 'email') {
    $t = read_token($in['token'] ?? '');
    if (!$t) json_out(['ok' => false, 'error' => 'This link has expired.'], 403);
    $rec = order_record($t['order']);
    if (empty($rec['paid_at'])) json_out(['ok' => false], 404);
    if ((int)($rec['email_count'] ?? 0) >= 3) json_out(['ok' => false, 'error' => 'Already sent. Please check your spam folder.'], 429);
    $sent = email_purchase($rec);
    if ($sent) order_record($t['order'], ['emailed_at' => date('c'), 'email_count' => (int)($rec['email_count'] ?? 0) + 1]);
    json_out(['ok' => $sent, 'email' => $rec['email']]);
}

/* 4. Free sample by email (a few per visitor per hour). */
if ($a === 'sample') {
    $email = clean($in['email'] ?? '', 120);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) json_out(['ok' => false, 'error' => 'Please enter a valid email.'], 422);
    $path = product_path(SAMPLE_FILE);
    if (!is_file($path)) json_out(['ok' => false, 'error' => 'The sample is not ready yet. Please message us on WhatsApp.'], 503);

    $ip = preg_replace('/[^0-9a-f:.]/i', '', $_SERVER['REMOTE_ADDR'] ?? '');
    $rl = orders_dir() . '/.rate-' . md5($ip . date('YmdH'));
    $n  = (int)@file_get_contents($rl);
    if ($n >= 3) json_out(['ok' => false, 'error' => 'Too many requests. Please try again later.'], 429);
    file_put_contents($rl, (string)($n + 1));

    $text = "Hello,\n\nHere is your free sample from the Digifox PDF Store (attached).\n\n"
          . "See all our PDFs: " . SITE . "/pdf-store/\n\n"
          . "Best regards,\nTeam Digifox Pro Solutions\n" . SITE . "/\n";
    $ok = send_text($email, 'Your free sample PDF from Digifox', $text, $path);
    if ($ok) file_put_contents(orders_dir() . '/free-sample-requests.csv', date('Y-m-d H:i') . ",$email\n", FILE_APPEND | LOCK_EX);
    json_out(['ok' => $ok, 'error' => $ok ? null : 'Could not send the email. Please try again.']);
}

json_out(['ok' => false], 400);
